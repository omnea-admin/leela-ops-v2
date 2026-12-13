<?php

namespace Leela\Ops\Tests\Costing;

use Leela\Ops\Articles\ArticleService;
use Leela\Ops\Catalog\PackFormatService;
use Leela\Ops\Catalog\ProductService;
use Leela\Ops\Catalog\VariantService;
use Leela\Ops\Costing\CostComponentService;
use Leela\Ops\Costing\TermsEvidenceService;
use Leela\Ops\Costing\VariantCostingService;
use Leela\Ops\People\CustomerService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

final class CostingMastersTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function components(): CostComponentService
    {
        return new CostComponentService(self::$db);
    }

    private function formats(): PackFormatService
    {
        return new PackFormatService(self::$db);
    }

    private function costings(): VariantCostingService
    {
        return new VariantCostingService(self::$db);
    }

    private function terms(): TermsEvidenceService
    {
        return new TermsEvidenceService(self::$db);
    }

    private function component(string $name, string $kind = 'container', array $extra = []): array
    {
        return $this->components()->create(self::ACTOR, array_merge(['kind' => $kind, 'name' => $name], $extra))['record'];
    }

    private function format(string $name): array
    {
        return $this->formats()->create(self::ACTOR, ['name' => $name, 'capacity_value' => '100', 'capacity_unit' => 'g'])['record'];
    }

    private function raw(string $name): array
    {
        return (new ArticleService(self::$db))->create(self::ACTOR, ['kind' => 'raw', 'name' => $name, 'fill_unit' => 'g'])['record'];
    }

    private function variant(string $product, string $title = 'Default'): array
    {
        $p = (new ProductService(self::$db))->create(self::ACTOR, ['name' => $product])['record'];

        return (new VariantService(self::$db))->create(self::ACTOR, ['product_id' => $p['id'], 'title' => $title])['record'];
    }

    // ------------------------------------------------------------------ components

    public function test_component_rules(): void
    {
        $jar = $this->component('Glass Jar 100 ml', 'container', ['capacity_value' => '100', 'capacity_unit' => 'ml', 'vendor_sku' => 'GJ-100']);
        $this->assertSame('100.000', $jar['capacity_value']);
        $this->assertTrue($jar['active']);
        $this->assertThrows(ConflictError::class, '/already exists/', fn () => $this->component('  glass   JAR 100 ml'));
        $this->component('Glass Jar 100 ml', 'label'); // same name, other kind
        $this->assertThrows(ValidationError::class, '/Kind must be one of/', fn () => $this->component('X', 'bottle'));
        $this->assertThrows(ValidationError::class, '/given together/', fn () => $this->component('Half capacity', 'container', ['capacity_value' => '5']));
        $this->assertThrows(ValidationError::class, '/selected supplier does not exist/', fn () => $this->component('No supplier', 'other', ['supplier_id' => '11111111-1111-4111-8111-111111111111']));
        $this->assertStringContainsString('leela_cost_components_capacity_pair_ck', $this->failure(fn () => self::$db->statement("UPDATE leela_cost_components SET capacity_unit = NULL WHERE id = '{$jar['id']}'")));
    }

    public function test_a_component_may_buy_a_packaging_article_only(): void
    {
        $articles = new ArticleService(self::$db);
        $cap = $articles->create(self::ACTOR, ['kind' => 'packaging', 'name' => 'Cap 38 mm'])['record'];
        $linked = $this->component('Cap component', 'other', ['article_id' => $cap['id']]);
        $this->assertSame($cap['id'], $linked['article_id']);
        $this->assertThrows(ValidationError::class, '/not a packaging article/', fn () => $this->component('Bad link', 'other', ['article_id' => $this->raw('Raw For Link')['id']]));
        $this->assertThrows(ConflictError::class, '/linked to 1 cost component/', fn () => $articles->delete(self::ACTOR, $cap['id'], $cap['version']));
    }

    public function test_a_component_used_by_a_pack_format_cannot_be_deleted(): void
    {
        $jar = $this->component('Used Jar');
        $format = $this->format('Used Format');
        $this->formats()->setLines(self::ACTOR, $format['id'], $format['version'], [['component_id' => $jar['id'], 'qty' => 1]]);
        $this->assertThrows(ConflictError::class, '/used by 1 pack format/', fn () => $this->components()->delete(self::ACTOR, $jar['id'], $jar['version']));
        $off = $this->components()->deactivate(self::ACTOR, $jar['id'], $jar['version']);
        $this->assertFalse($off['active']);
    }

    // ------------------------------------------------------------------ pack format lines

    public function test_pack_format_lines_are_replaced_as_a_whole(): void
    {
        $jar = $this->component('Line Jar');
        $label = $this->component('Line Label', 'label');
        $format = $this->format('Lines Format');
        $done = $this->formats()->setLines(self::ACTOR, $format['id'], $format['version'], [
            ['component_id' => $jar['id'], 'qty' => '1'], ['component_id' => $label['id'], 'qty' => '2.5'],
        ]);
        $this->assertCount(2, $done['lines']);
        $this->assertSame('2.5000', $done['lines'][1]['qty']);
        $this->assertSame(2, $done['version']);
        $again = $this->formats()->setLines(self::ACTOR, $format['id'], 2, [['component_id' => $label['id'], 'qty' => '1']]);
        $this->assertCount(1, $again['lines']);
        $this->assertThrows(ConflictError::class, '/only once/', fn () => $this->formats()->setLines(self::ACTOR, $format['id'], 3, [['component_id' => $jar['id']], ['component_id' => $jar['id']]]));
        $this->assertThrows(ValidationError::class, '/above 0/', fn () => $this->formats()->setLines(self::ACTOR, $format['id'], 3, [['component_id' => $jar['id'], 'qty' => '0']]));
        $this->assertThrows(ValidationError::class, '/does not exist/', fn () => $this->formats()->setLines(self::ACTOR, $format['id'], 3, [['component_id' => '11111111-1111-4111-8111-111111111111']]));
        $this->assertThrows(ConcurrentEditError::class, '/changed by someone else/', fn () => $this->formats()->setLines(self::ACTOR, $format['id'], 1, []));
        $this->assertCount(1, $this->formats()->lines($format['id']), 'a refused change leaves the lines alone');
    }

    // ------------------------------------------------------------------ variant costings

    public function test_variant_costing_links_variant_raw_article_and_pack_format(): void
    {
        $variant = $this->variant('Camphor Cube', '100 g');
        $raw = $this->raw('Camphor Powder');
        $format = $this->format('Camphor Format');
        $costing = $this->costings()->create(self::ACTOR, ['variant_id' => $variant['id'], 'article_id' => $raw['id'], 'fill_qty' => '100', 'pack_format_id' => $format['id'], 'reference_mrp' => '120'])['record'];
        $this->assertSame('Camphor Cube 100 g', $costing['display_name'], 'defaults to product and variant name');
        $this->assertSame('100.000', $costing['fill_qty']);
        $this->assertSame('120.00', $costing['reference_mrp']);

        $this->assertThrows(ConflictError::class, '/already has a costing/', fn () => $this->costings()->create(self::ACTOR, ['variant_id' => $variant['id'], 'article_id' => $raw['id'], 'fill_qty' => '50', 'pack_format_id' => $format['id']]));
        $other = $this->variant('Other Product');
        $packaging = (new ArticleService(self::$db))->create(self::ACTOR, ['kind' => 'packaging', 'name' => 'Not Raw'])['record'];
        $this->assertThrows(ValidationError::class, '/not a raw article/', fn () => $this->costings()->create(self::ACTOR, ['variant_id' => $other['id'], 'article_id' => $packaging['id'], 'fill_qty' => '1', 'pack_format_id' => $format['id']]));
        $this->assertThrows(ValidationError::class, '/above 0/', fn () => $this->costings()->create(self::ACTOR, ['variant_id' => $other['id'], 'article_id' => $raw['id'], 'fill_qty' => '0', 'pack_format_id' => $format['id']]));
        $this->assertThrows(ValidationError::class, '/variant does not exist/', fn () => $this->costings()->create(self::ACTOR, ['variant_id' => '11111111-1111-4111-8111-111111111111', 'article_id' => $raw['id'], 'fill_qty' => '1', 'pack_format_id' => $format['id']]));
        $this->assertThrows(ValidationError::class, '/cannot be moved/', fn () => $this->costings()->update(self::ACTOR, $costing['id'], $costing['version'], ['variant_id' => $other['id']]));

        $this->assertThrows(ConflictError::class, '/used by 1 variant costing/', fn () => $this->formats()->delete(self::ACTOR, $format['id'], $format['version']));
        $this->assertThrows(ConflictError::class, '/raw item of 1 variant costing/', fn () => (new ArticleService(self::$db))->delete(self::ACTOR, $raw['id'], $raw['version']));

        $gone = $this->costings()->delete(self::ACTOR, $costing['id'], $costing['version']);
        $this->assertNotNull($gone['deleted_at']);
        $again = $this->costings()->create(self::ACTOR, ['variant_id' => $variant['id'], 'article_id' => $raw['id'], 'fill_qty' => '100', 'pack_format_id' => $format['id']])['record'];
        $this->assertNotSame($costing['id'], $again['id'], 'a deleted costing frees the variant');
    }

    // ------------------------------------------------------------------ evidence

    public function test_component_prices_are_void_only(): void
    {
        $jar = $this->component('Priced Jar');
        $price = $this->terms()->addComponentPrice(self::ACTOR, ['component_id' => $jar['id'], 'unit_cost' => '8.25', 'valid_from' => '2026-12-01', 'source' => 'invoice', 'reference' => 'INV-9']);
        $this->assertSame('8.2500', $price['unit_cost']);
        $this->assertThrows(ValidationError::class, '/Source must be one of/', fn () => $this->terms()->addComponentPrice(self::ACTOR, ['component_id' => $jar['id'], 'unit_cost' => '1', 'valid_from' => '2026-12-01', 'source' => 'gossip']));
        $this->assertThrows(ValidationError::class, '/Unit cost is required/', fn () => $this->terms()->addComponentPrice(self::ACTOR, ['component_id' => $jar['id'], 'unit_cost' => '-1', 'valid_from' => '2026-12-01', 'source' => 'quote']));
        $this->assertStringContainsString('can only be voided', $this->failure(fn () => self::$db->statement("UPDATE leela_cost_component_prices SET unit_cost = 1 WHERE id = '{$price['id']}'")));
        $this->assertStringContainsString('append-only', $this->failure(fn () => self::$db->statement("DELETE FROM leela_cost_component_prices WHERE id = '{$price['id']}'")));
        $this->assertThrows(ValidationError::class, '/reason is required/', fn () => $this->terms()->voidComponentPrice('user-2', $price['id'], ' '));
        $voided = $this->terms()->voidComponentPrice('user-2', $price['id'], 'wrong invoice');
        $this->assertSame('user-2', $voided['voided_by']);
        $this->assertThrows(ConflictError::class, '/already voided/', fn () => $this->terms()->voidComponentPrice('user-2', $price['id'], 'again'));
        $this->assertCount(0, $this->terms()->componentPrices($jar['id']));
        $this->assertCount(1, $this->terms()->componentPrices($jar['id'], true));
        $this->assertSame(1, self::$db->table('audit_log')->where('entity_id', $price['id'])->where('action', 'void')->count());
    }

    public function test_channel_terms_rules_and_void_only(): void
    {
        $customer = (new CustomerService(self::$db))->create(self::ACTOR, ['display_name' => 'Sri Lakshmi Stores', 'customer_type' => 'kiranam'])['record'];
        $variant = $this->variant('Terms Product');
        $term = $this->terms()->addChannelTerm(self::ACTOR, [
            'customer_type' => 'kiranam', 'account_id' => $customer['id'], 'variant_id' => $variant['id'],
            'margin_basis' => 'pct_off_mrp', 'margin_value' => '20', 'credit_days' => '15', 'valid_from' => '2026-12-01',
        ]);
        $this->assertSame('Sri Lakshmi Stores', $term['account_name'], 'the account name is remembered');
        $this->assertSame('20.0000', $term['margin_value']);
        $this->assertSame(15, (int) $term['credit_days']);
        $this->assertNull($term['extra_deduction_pct']);

        $base = ['customer_type' => 'kiranam', 'valid_from' => '2026-12-01'];
        $this->assertThrows(ValidationError::class, '/at least one of/', fn () => $this->terms()->addChannelTerm(self::ACTOR, $base));
        $this->assertThrows(ValidationError::class, '/given together/', fn () => $this->terms()->addChannelTerm(self::ACTOR, $base + ['margin_basis' => 'pct_off_mrp']));
        $this->assertThrows(ValidationError::class, '/below 95/', fn () => $this->terms()->addChannelTerm(self::ACTOR, $base + ['margin_basis' => 'pct_off_mrp', 'margin_value' => '95']));
        $this->terms()->addChannelTerm(self::ACTOR, $base + ['margin_basis' => 'fixed_rs_off_mrp', 'margin_value' => '95']); // a rupee amount may be large
        $this->assertThrows(ValidationError::class, '/Unknown customer type/', fn () => $this->terms()->addChannelTerm(self::ACTOR, ['customer_type' => 'martian'] + $base + ['credit_days' => 5]));
        $this->assertThrows(ValidationError::class, '/0 to 365/', fn () => $this->terms()->addChannelTerm(self::ACTOR, $base + ['credit_days' => 400]));
        $this->assertThrows(ValidationError::class, '/Extra Deduction/', fn () => $this->terms()->addChannelTerm(self::ACTOR, $base + ['extra_deduction_pct' => '60']));
        $this->assertThrows(ValidationError::class, '/account does not exist/', fn () => $this->terms()->addChannelTerm(self::ACTOR, $base + ['credit_days' => 5, 'account_id' => '11111111-1111-4111-8111-111111111111']));

        $this->assertStringContainsString('leela_channel_terms_something_ck', $this->failure(fn () => self::$db->statement(
            "INSERT INTO leela_channel_terms (id, customer_type, valid_from, entered_by, entered_at) VALUES (UUID(), 'kiranam', '2026-12-01', 't', NOW(3))"
        )));
        $this->assertStringContainsString('can only be voided', $this->failure(fn () => self::$db->statement("UPDATE leela_channel_terms SET credit_days = 99 WHERE id = '{$term['id']}'")));
        $this->assertStringContainsString('append-only', $this->failure(fn () => self::$db->statement("DELETE FROM leela_channel_terms WHERE id = '{$term['id']}'")));
        $this->assertStringContainsString('only the void fields', $this->failure(fn () => self::$db->statement(
            "UPDATE leela_channel_terms SET credit_days = 99, voided_at = NOW(3), voided_by = 'x', void_reason = 'y' WHERE id = '{$term['id']}'"
        )));
        $this->terms()->voidChannelTerm('user-2', $term['id'], 'wrong account');
        $this->assertCount(1, $this->terms()->channelTerms('kiranam'), 'only the unvoided fixed-rupee term is left');
        $this->assertCount(2, $this->terms()->channelTerms('kiranam', true));
    }

    public function test_freight_rates(): void
    {
        $customer = (new CustomerService(self::$db))->create(self::ACTOR, ['display_name' => 'Freight Customer', 'customer_type' => 'pooja_store'])['record'];
        $all = $this->terms()->addFreightRate(self::ACTOR, ['cost_per_carton' => '45', 'valid_from' => '2026-12-01']);
        $this->assertNull($all['customer_type']);
        $this->assertSame('45.00', $all['cost_per_carton']);
        $byType = $this->terms()->addFreightRate(self::ACTOR, ['customer_type' => 'pooja_store', 'cost_per_carton' => '60', 'valid_from' => '2026-12-01']);
        $byAccount = $this->terms()->addFreightRate(self::ACTOR, ['customer_type' => 'pooja_store', 'account_id' => $customer['id'], 'cost_per_carton' => '75', 'valid_from' => '2026-12-01']);
        $this->assertSame('Freight Customer', $byAccount['account_name']);
        $this->assertThrows(ValidationError::class, '/needs its customer type/', fn () => $this->terms()->addFreightRate(self::ACTOR, ['account_id' => $customer['id'], 'cost_per_carton' => '1', 'valid_from' => '2026-12-01']));
        $this->assertThrows(ValidationError::class, '/Cost per Carton is required/', fn () => $this->terms()->addFreightRate(self::ACTOR, ['cost_per_carton' => '-5', 'valid_from' => '2026-12-01']));
        $this->assertStringContainsString('leela_outbound_freight_rates_account_type_ck', $this->failure(fn () => self::$db->statement(
            "INSERT INTO leela_outbound_freight_rates (id, account_id, account_name, cost_per_carton, valid_from, entered_by, entered_at) VALUES (UUID(), '{$customer['id']}', 'x', 1, '2026-12-01', 't', NOW(3))"
        )));
        $this->terms()->voidFreightRate('user-2', $byType['id'], 'typo');
        $this->assertCount(2, $this->terms()->freightRates());
        $this->assertCount(3, $this->terms()->freightRates(true));
        $this->assertNotNull($byAccount['id']);
    }
}
