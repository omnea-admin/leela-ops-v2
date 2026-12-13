<?php

namespace Leela\Ops\Tests\Costing;

use Leela\Ops\Costing\CostingEngine as E;
use PHPUnit\Framework\TestCase;

/** Port of leela-ops tests/costing-engine.test.mjs. Pure: no database. */
final class CostingEngineTest extends TestCase
{
    private function sesame(): array
    {
        return ['id' => 'm1', 'name' => 'Sesame Oil', 'fill_unit' => 'ml', 'density_kg_per_l' => '0.92', 'fill_loss_pct' => '1'];
    }

    private function comp(string $kind, string $name): array
    {
        return ['id' => $kind, 'kind' => $kind, 'name' => $name];
    }

    private function mini(): array
    {
        $p = fn (string $cost) => ['unit_cost' => $cost, 'valid_from' => '2026-09-01'];

        return ['packing_loss_pct' => '2', 'units_per_carton' => 48, 'lines' => [
            ['qty' => 1, 'component' => $this->comp('container', 'Mini jar'), 'price' => $p('6')],
            ['qty' => 1, 'component' => $this->comp('label', 'Mini label'), 'price' => $p('2')],
            ['qty' => 1, 'component' => $this->comp('wad_seal', 'Wad'), 'price' => $p('0.5')],
            ['qty' => 1, 'component' => $this->comp('pvc_sleeve', 'Sleeve'), 'price' => $p('0.5')],
            ['qty' => 1, 'component' => $this->comp('labour', 'Filling + sealing'), 'price' => $p('1')],
            ['qty' => 1, 'component' => $this->comp('carton', 'Carton 48'), 'price' => $p('24')],
        ]];
    }

    public function test_effective_row_latest_valid_from_wins_voided_and_future_rows_ignored(): void
    {
        $rows = [
            ['id' => 'a', 'valid_from' => '2026-09-01', 'entered_at' => '2026-09-01 00:00:00'],
            ['id' => 'b', 'valid_from' => '2026-10-01', 'entered_at' => '2026-10-01 00:00:00'],
            ['id' => 'c', 'valid_from' => '2026-10-01', 'entered_at' => '2026-10-02 00:00:00'],
            ['id' => 'd', 'valid_from' => '2026-10-05', 'entered_at' => '2026-10-05 00:00:00', 'voided_at' => '2026-10-05 01:00:00'],
            ['id' => 'e', 'valid_from' => '2026-12-01', 'entered_at' => '2026-10-05 00:00:00'],
        ];
        $this->assertSame('c', E::effectiveRow($rows, '2026-10-07')['id']);
        $this->assertSame('a', E::effectiveRow($rows, '2026-09-15')['id']);
        $this->assertNull(E::effectiveRow($rows, '2026-08-01'));
    }

    public function test_landed_cost_splits_the_trip_charge_by_weight_and_skips_voided_trips(): void
    {
        $landed = E::landedReceipts([
            ['id' => 't1', 'trip_date' => '2026-10-01', 'trip_cost' => '1500', 'entered_at' => '2026-10-01 10:00:00', 'receipts' => [
                ['id' => 'r1', 'article_id' => 'm1', 'qty_kg' => '400', 'price_per_kg' => '300'],
                ['id' => 'r2', 'article_id' => 'm2', 'qty_kg' => '100', 'price_per_kg' => '200'],
            ]],
            ['id' => 't2', 'trip_date' => '2026-10-02', 'trip_cost' => '999', 'voided_at' => '2026-10-02 00:00:00', 'receipts' => [['id' => 'r3', 'article_id' => 'm1', 'qty_kg' => '1', 'price_per_kg' => '1']]],
        ]);
        $this->assertCount(2, $landed);
        $this->assertEquals(3, $landed[0]['freight_per_kg']);
        $this->assertEquals(303, $landed[0]['landed_per_kg']);
        $this->assertEquals(203, $landed[1]['landed_per_kg']);
    }

    public function test_material_cost_is_the_latest_receipt_then_an_estimate_and_reports_the_average(): void
    {
        $receipts = E::landedReceipts([
            ['id' => 't1', 'trip_date' => '2026-06-01', 'trip_cost' => '0', 'receipts' => [['id' => 'a', 'article_id' => 'm1', 'qty_kg' => '100', 'price_per_kg' => '300']]],
            ['id' => 't2', 'trip_date' => '2026-09-01', 'trip_cost' => '500', 'receipts' => [['id' => 'b', 'article_id' => 'm1', 'qty_kg' => '100', 'price_per_kg' => '330']]],
        ]);
        $c = E::materialCostPerKg($receipts, [['cost_per_kg' => '999', 'valid_from' => '2026-10-01', 'source' => 'quote']], '2026-10-07');
        $this->assertSame('receipt', $c['basis']);
        $this->assertEquals(335, $c['per_kg']);
        $this->assertEquals(317.5, $c['wac365']);
        $e = E::materialCostPerKg([], [['cost_per_kg' => '310', 'valid_from' => '2026-10-01', 'source' => 'quote']], '2026-10-07');
        $this->assertSame('quote', $e['basis']);
        $this->assertEquals(310, $e['per_kg']);
        $this->assertNull(E::materialCostPerKg([], [], '2026-10-07')['per_kg']);
    }

    public function test_kg_per_pack(): void
    {
        $this->assertEqualsWithDelta(0.092, E::materialKgPerPack($this->sesame(), 100), 1e-9);
        $this->assertEquals(0.03, E::materialKgPerPack(['fill_unit' => 'g'], 30));
        $this->assertNull(E::materialKgPerPack(['fill_unit' => 'ml'], 100));
    }

    public function test_pack_cost_loss_on_physical_parts_not_labour_and_carton_shared(): void
    {
        $p = E::packCost($this->mini());
        $this->assertEquals(10.69, $p['total']); // (6+2+0.5+0.5) x 1.02 = 9.18, labour 1, carton 24/48 x 1.02 = 0.51
        $this->assertSame([], $p['flags']);
        $lines = array_merge(array_slice($this->mini()['lines'], 0, 5), [['qty' => 1, 'component' => $this->comp('other', 'Shrink'), 'price' => null]]);
        $missing = E::packCost(['lines' => $lines] + $this->mini());
        $this->assertNull($missing['total']);
        $this->assertSame('missing_component_price', $missing['flags'][0]['code']);
        $this->assertSame('missing_units_per_carton', E::packCost(['units_per_carton' => null] + $this->mini())['flags'][0]['code']);
    }

    public function test_unit_cost_sesame_mini_100_ml(): void
    {
        $u = E::unitCost($this->sesame(), 100, ['per_kg' => 365, 'basis' => 'receipt', 'date' => '2026-10-01'], E::packCost($this->mini()), '2026-10-07');
        $this->assertEquals(33.9158, $u['material']); // 0.092 kg x 365 x 1.01
        $this->assertEquals(44.6058, $u['total']);
        $this->assertSame([], $u['flags']);
        $stale = E::unitCost($this->sesame(), 100, ['per_kg' => 365, 'basis' => 'receipt', 'date' => '2026-01-01'], E::packCost($this->mini()), '2026-10-07');
        $this->assertSame('stale_material_cost', $stale['flags'][0]['code']);
    }

    public function test_terms_resolution_from_general_to_specific_field_by_field(): void
    {
        $V = 'variant-1';
        $R = 'account-9';
        $rows = [
            ['id' => 't', 'customer_type' => 'supermarket', 'margin_basis' => 'pct_off_mrp', 'margin_value' => '35', 'credit_days' => 30, 'valid_from' => '2026-01-01'],
            ['id' => 'tv', 'customer_type' => 'supermarket', 'variant_id' => $V, 'margin_basis' => 'pct_off_mrp', 'margin_value' => '38', 'valid_from' => '2026-01-01'],
            ['id' => 'ta', 'customer_type' => 'supermarket', 'account_id' => $R, 'account_name' => 'Reliance', 'margin_basis' => 'pct_off_mrp', 'margin_value' => '32', 'extra_deduction_pct' => '3', 'valid_from' => '2026-01-01'],
            ['id' => 'old', 'customer_type' => 'supermarket', 'margin_basis' => 'pct_off_mrp', 'margin_value' => '30', 'valid_from' => '2025-01-01'],
            ['id' => 'k', 'customer_type' => 'kiranam', 'margin_basis' => 'fixed_rs_off_mrp', 'margin_value' => '10', 'valid_from' => '2026-01-01'],
        ];
        $plain = E::resolveTerms($rows, ['customer_type' => 'supermarket'], '2026-10-07');
        $this->assertEquals(['basis' => 'pct_off_mrp', 'value' => 35], $plain['margin']);
        $this->assertEquals(30, $plain['credit_days']);
        $this->assertEquals(38, E::resolveTerms($rows, ['customer_type' => 'supermarket', 'variant_id' => $V], '2026-10-07')['margin']['value']);
        $reliance = E::resolveTerms($rows, ['customer_type' => 'supermarket', 'account_id' => $R, 'variant_id' => $V], '2026-10-07');
        $this->assertEquals(32, $reliance['margin']['value']); // the account beats type+variant
        $this->assertEquals(3, $reliance['extra_deduction_pct']);
        $this->assertEquals(30, $reliance['credit_days']); // inherited from the type
        $this->assertSame('type', $reliance['sources']['credit_days']['scope']);
        $this->assertEquals(30, E::resolveTerms($rows, ['customer_type' => 'supermarket'], '2025-06-01')['margin']['value']);
        $this->assertEquals(['basis' => 'fixed_rs_off_mrp', 'value' => 10], E::resolveTerms($rows, ['customer_type' => 'kiranam'], '2026-10-07')['margin']);
    }

    public function test_freight_resolution_account_then_type_then_all(): void
    {
        $rows = [
            ['id' => 'all', 'customer_type' => null, 'cost_per_carton' => '120', 'valid_from' => '2026-01-01'],
            ['id' => 'sm', 'customer_type' => 'supermarket', 'cost_per_carton' => '200', 'valid_from' => '2026-01-01'],
            ['id' => 'rel', 'customer_type' => 'supermarket', 'account_id' => 'account-9', 'account_name' => 'Reliance', 'cost_per_carton' => '260', 'valid_from' => '2026-01-01'],
        ];
        $this->assertEquals(120, E::resolveFreight($rows, ['customer_type' => 'kiranam'], '2026-10-07')['per_carton']);
        $this->assertEquals(200, E::resolveFreight($rows, ['customer_type' => 'supermarket'], '2026-10-07')['per_carton']);
        $this->assertEquals(260, E::resolveFreight($rows, ['customer_type' => 'supermarket', 'account_id' => 'account-9'], '2026-10-07')['per_carton']);
        $this->assertNull(E::resolveFreight([], ['customer_type' => 'kiranam'], '2026-10-07'));
    }

    public function test_a_35_percent_chain_on_sesame_mini_at_mrp_60_is_a_loss_and_min_viable_mrp_is_exact(): void
    {
        $input = ['mrp' => 60, 'gst_rate' => 5, 'unit_cost' => 44.6054,
            'terms' => ['margin' => ['basis' => 'pct_off_mrp', 'value' => 35], 'extra_deduction_pct' => 0, 'credit_days' => 0, 'listing_fee_per_unit' => 0],
            'freight' => ['per_carton' => 240], 'units_per_carton' => 48, 'cost_of_credit_pct' => 18, 'target_pct' => 15];
        $e = E::channelEconomics($input);
        $this->assertEquals(39, $e['buy_price_incl']);
        $this->assertEquals(37.1429, $e['net_revenue']);
        $this->assertEquals(5, $e['freight']);
        $this->assertLessThan(0, $e['contribution']);
        $codes = array_column($e['flags'], 'code');
        $this->assertContains('loss', $codes);
        $this->assertContains('mrp_change_needed', $codes);
        // at the min viable MRP the contribution reaches the target, one rupee less it does not
        $at = fn (int $mrp) => E::channelEconomics(['mrp' => $mrp, 'terms' => ['margin' => ['basis' => 'pct_off_mrp', 'value' => 35]]] + $input);
        $this->assertGreaterThanOrEqual(15, $at($e['min_viable_mrp'])['contribution_pct']);
        $this->assertLessThan(15, $at($e['min_viable_mrp'] - 1)['contribution_pct']);
    }

    public function test_kiranam_fixed_discount_consumer_pays_mrp_credit_and_deductions_reduce_contribution(): void
    {
        $base = ['mrp' => 60, 'gst_rate' => 5, 'unit_cost' => 40, 'freight' => null, 'units_per_carton' => 48, 'cost_of_credit_pct' => 18, 'target_pct' => 10];
        $kir = E::channelEconomics(['terms' => ['margin' => ['basis' => 'fixed_rs_off_mrp', 'value' => 10]]] + $base);
        $this->assertEquals(50, $kir['buy_price_incl']);
        $this->assertEquals(47.619, $kir['net_revenue']);
        $this->assertEquals(7.619, $kir['contribution']);
        $this->assertEquals(60, E::channelEconomics(['is_consumer' => true, 'terms' => []] + $base)['buy_price_incl']);
        $chain = E::channelEconomics(['terms' => ['margin' => ['basis' => 'fixed_rs_off_mrp', 'value' => 10], 'extra_deduction_pct' => 5, 'credit_days' => 60]] + $base);
        $this->assertLessThan($kir['contribution'], $chain['contribution']);
        $this->assertEquals(2.381, $chain['deductions']);
        $this->assertEquals(1.409, $chain['credit_cost']);
        $this->assertContains('missing_terms', array_column(E::channelEconomics(['terms' => []] + $base)['flags'], 'code'));
        $this->assertContains('missing_gst_rate', array_column(E::channelEconomics(['gst_rate' => null, 'terms' => [], 'is_consumer' => true] + $base)['flags'], 'code'));
    }

    public function test_min_viable_mrp_formulas_and_impossible_terms(): void
    {
        $this->assertSame(42, E::minViableMrp(40, 5, null, 0, 0, 0, 0, 0));
        $this->assertSame(52, E::minViableMrp(40, 5, ['basis' => 'fixed_rs_off_mrp', 'value' => 10]));
        $this->assertSame(65, E::minViableMrp(40, 5, ['basis' => 'pct_off_mrp', 'value' => 35]));
        $this->assertNull(E::minViableMrp(40, 5, null, 60, 0, 0, 0, 40));
    }

    public function test_rounding_matches_javascript_for_halves_and_negatives(): void
    {
        $this->assertEquals(-2, E::round(-2.5, 0));
        $this->assertEquals(3, E::round(2.5, 0));
        $this->assertNull(E::round(null));
        $this->assertEquals(1.005, E::round(1.0049999, 3));
    }
}
