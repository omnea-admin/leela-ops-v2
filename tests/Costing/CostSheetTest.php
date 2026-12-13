<?php

namespace Leela\Ops\Tests\Costing;

use Leela\Ops\Articles\ArticleService;
use Leela\Ops\Catalog\PackFormatService;
use Leela\Ops\Catalog\ProductService;
use Leela\Ops\Catalog\VariantService;
use Leela\Ops\Costing\CostComponentService;
use Leela\Ops\Costing\CostEvidenceService;
use Leela\Ops\Costing\CostSheetService;
use Leela\Ops\Costing\TermsEvidenceService;
use Leela\Ops\Costing\VariantCostingService;
use Leela\Ops\Tests\DatabaseTestCase;

/** The cost sheet read from real tables: the "Sesame Mini" worked example of the costing engine. */
final class CostSheetTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private const AS_OF = '2026-12-13';

    private static string $variantId;

    private static string $formatId;

    private static string $articleId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::seed();
    }

    private static function seed(): void
    {
        $articles = new ArticleService(self::$db);
        $raw = $articles->create(self::ACTOR, ['kind' => 'raw', 'name' => 'Sesame Oil', 'fill_unit' => 'ml', 'density_kg_per_l' => '0.92', 'fill_loss_pct' => '1'])['record'];
        self::$articleId = $raw['id'];
        (new CostEvidenceService(self::$db))->recordTrip(self::ACTOR, ['trip_date' => '2026-12-01', 'trip_cost' => '0'], [['article_id' => $raw['id'], 'qty_kg' => '100', 'price_per_kg' => '365']]);

        $components = new CostComponentService(self::$db);
        $terms = new TermsEvidenceService(self::$db);
        $formats = new PackFormatService(self::$db);
        $format = $formats->create(self::ACTOR, ['name' => 'Mini 100 ml', 'packing_loss_pct' => '2', 'units_per_carton' => 48])['record'];
        $lines = [];
        foreach ([['container', 'Mini jar', '6'], ['label', 'Mini label', '2'], ['wad_seal', 'Wad', '0.5'], ['pvc_sleeve', 'Sleeve', '0.5'], ['labour', 'Filling', '1'], ['carton', 'Carton 48', '24']] as [$kind, $name, $cost]) {
            $component = $components->create(self::ACTOR, ['kind' => $kind, 'name' => $name])['record'];
            $terms->addComponentPrice(self::ACTOR, ['component_id' => $component['id'], 'unit_cost' => $cost, 'valid_from' => '2026-12-01', 'source' => 'invoice']);
            $lines[] = ['component_id' => $component['id'], 'qty' => '1'];
        }
        $formats->setLines(self::ACTOR, $format['id'], $format['version'], $lines);
        self::$formatId = $format['id'];

        $product = (new ProductService(self::$db))->create(self::ACTOR, ['name' => 'Sesame Oil', 'gst_percent' => '5'])['record'];
        $variant = (new VariantService(self::$db))->create(self::ACTOR, ['product_id' => $product['id'], 'title' => 'Mini'])['record'];
        self::$variantId = $variant['id'];
        (new VariantCostingService(self::$db))->create(self::ACTOR, [
            'variant_id' => $variant['id'], 'article_id' => $raw['id'], 'fill_qty' => '100', 'pack_format_id' => $format['id'],
            'reference_mrp' => '60', 'display_name' => 'Sesame Mini',
        ]);
        $terms->addChannelTerm(self::ACTOR, ['customer_type' => 'kiranam', 'margin_basis' => 'fixed_rs_off_mrp', 'margin_value' => '10', 'valid_from' => '2026-12-01']);
    }

    public function test_the_sheet_prices_a_variant_for_every_channel_from_the_tables(): void
    {
        $sheet = (new CostSheetService(self::$db))->costSheet(self::AS_OF);

        $this->assertSame('costing-v1', $sheet['formula_version']);
        $this->assertSame(['consumer', 'kiranam'], array_column($sheet['channels'], 'key'), 'consumer, then types with a live type-level term');
        $this->assertCount(1, $sheet['rows']);
        $row = $sheet['rows'][0];
        $this->assertSame('Sesame Mini', $row['display_name']);
        $this->assertSame('100 ml', $row['fill']);
        $this->assertEquals(365, $row['material']['per_kg']);
        $this->assertSame('receipt', $row['material']['basis']);
        $this->assertEquals(33.9158, $row['unit']['material']);
        $this->assertEquals(10.69, $row['unit']['pack']);
        $this->assertEquals(44.6058, $row['unit']['total']);
        $this->assertSame([], $row['flags']);
        $this->assertEquals(60, $row['mrp']);
        $this->assertSame('reference MRP (sheet)', $row['mrp_source']);

        $consumer = $row['economics']['consumer'];
        $this->assertEquals(60, $consumer['buy_price_incl']);
        $this->assertEquals(12.5371, $consumer['contribution']);
        $this->assertEquals(21.94, $consumer['contribution_pct']);

        $kiranam = $row['economics']['kiranam'];
        $this->assertEquals(50, $kiranam['buy_price_incl']);
        $this->assertEquals(47.619, $kiranam['net_revenue']);
        $this->assertEquals(3.0132, $kiranam['contribution']);
        $this->assertEquals(6.33, $kiranam['contribution_pct']);
        $this->assertEquals(66, $kiranam['min_viable_mrp']);
        $codes = array_column($kiranam['flags'], 'code');
        $this->assertContains('below_target', $codes);
        $this->assertContains('mrp_change_needed', $codes);
    }

    public function test_an_approved_mrp_overrides_the_reference_and_voided_evidence_is_ignored(): void
    {
        $service = new CostSheetService(self::$db);
        $sheet = $service->costSheet(self::AS_OF, [self::$variantId => 70]);
        $this->assertEquals(70, $sheet['rows'][0]['mrp']);
        $this->assertSame('approved price', $sheet['rows'][0]['mrp_source']);

        // a dearer receipt, then void it: the sheet follows the live receipts only
        $evidence = new CostEvidenceService(self::$db);
        $trip = $evidence->recordTrip(self::ACTOR, ['trip_date' => '2026-12-10', 'trip_cost' => '0'], [['article_id' => self::$articleId, 'qty_kg' => '10', 'price_per_kg' => '500']]);
        $this->assertEquals(500, $service->costSheet(self::AS_OF)['rows'][0]['material']['per_kg']);
        $evidence->voidTrip(self::ACTOR, $trip['id'], 'entered by mistake');
        $this->assertEquals(365, $service->costSheet(self::AS_OF)['rows'][0]['material']['per_kg']);
        $this->assertEquals(365, $service->costSheet('2026-12-05')['rows'][0]['material']['per_kg'], 'as of an earlier day');
    }

    public function test_settings_change_the_target_and_the_csv_has_one_row_per_variant_and_channel(): void
    {
        $service = new CostSheetService(self::$db, ['target_pct' => 5]);
        $sheet = $service->costSheet(self::AS_OF);
        $this->assertNotContains('below_target', array_column($sheet['rows'][0]['economics']['kiranam']['flags'], 'code'), '6.33 percent clears a 5 percent target');

        $csv = $service->csvRows($sheet);
        $this->assertCount(2, $csv);
        $this->assertSame('Kiranam', $csv[1]['channel']);
        $this->assertSame('₹10 off MRP', $csv[1]['margin']);
        $this->assertSame('pays MRP', $csv[0]['margin']);
        $this->assertEquals(44.6058, $csv[1]['unit_cost_ex_gst']);
    }

    public function test_a_variant_with_no_receipt_or_estimate_is_flagged_not_priced(): void
    {
        $articles = new ArticleService(self::$db);
        $raw = $articles->create(self::ACTOR, ['kind' => 'raw', 'name' => 'Unbought Oil', 'fill_unit' => 'g'])['record'];
        $product = (new ProductService(self::$db))->create(self::ACTOR, ['name' => 'Unbought', 'gst_percent' => '5'])['record'];
        $variant = (new VariantService(self::$db))->create(self::ACTOR, ['product_id' => $product['id'], 'title' => 'Default'])['record'];
        (new VariantCostingService(self::$db))->create(self::ACTOR, ['variant_id' => $variant['id'], 'article_id' => $raw['id'], 'fill_qty' => '50', 'pack_format_id' => self::$formatId, 'reference_mrp' => '40']);
        $row = collect((new CostSheetService(self::$db))->costSheet(self::AS_OF)['rows'])->firstWhere('variant_id', $variant['id']);
        $this->assertNull($row['unit']['total']);
        $this->assertContains('missing_material_cost', array_column($row['flags'], 'code'));
        $this->assertNull($row['economics']['consumer']['contribution']);
    }
}
