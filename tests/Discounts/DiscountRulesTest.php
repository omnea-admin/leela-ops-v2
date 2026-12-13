<?php

namespace Leela\Ops\Tests\Discounts;

use Leela\Ops\Catalog\ProductService;
use Leela\Ops\Catalog\VariantService;
use Leela\Ops\Discounts\DiscountRuleService;
use Leela\Ops\Discounts\DiscountService;
use Leela\Ops\People\CustomerService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

final class DiscountRulesTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function rules(): DiscountRuleService
    {
        return new DiscountRuleService(self::$db);
    }

    private function service(): DiscountService
    {
        return new DiscountService(self::$db);
    }

    private function variant(string $product, string $title = 'Default'): array
    {
        $p = (new ProductService(self::$db))->create(self::ACTOR, ['name' => $product.' '.bin2hex(random_bytes(3))])['record'];

        return (new VariantService(self::$db))->create(self::ACTOR, ['product_id' => $p['id'], 'title' => $title])['record'];
    }

    private function rule(array $values = []): array
    {
        return $this->rules()->create(self::ACTOR, array_merge(['name' => 'Rule '.bin2hex(random_bytes(3)), 'scope' => 'order', 'action_type' => 'percentage_discount', 'action_value' => '10'], $values))['record'];
    }

    public function test_create_makes_a_handle_normalises_lists_and_stores_targets(): void
    {
        $v1 = $this->variant('Handle Product', 'A');
        $v2 = $this->variant('Handle Product B', 'B');
        $rule = $this->rules()->create(self::ACTOR, [
            'name' => 'Diwali  Special!', 'scope' => 'Product', 'campaign' => 'Diwali', 'action_type' => 'fixed_discount', 'action_value' => '₹5',
            'customer_type' => 'kiranam', 'min_qty' => '3', 'min_amount' => '1,000', 'pin_codes' => "518002, 518001,518002\n", 'place_of_supply' => ['Andhra Pradesh', ' '],
            'variant_ids' => [$v1['id'], $v2['id'], $v1['id']], 'ends_at' => '2026-12-31', 'priority' => '-5',
        ])['record'];
        $this->assertSame('diwali-special', $rule['handle']);
        $this->assertSame('product', $rule['scope']);
        $this->assertSame('5.0000', $rule['action_value']);
        $this->assertSame('1000.00', $rule['min_amount']);
        $this->assertSame(['518002', '518001'], $rule['pin_codes']);
        $this->assertSame(['Andhra Pradesh'], $rule['place_of_supply']);
        $this->assertSame(-5, $rule['priority']);
        $this->assertSame(3, $rule['min_qty']);
        $this->assertTrue($rule['active']);
        $this->assertFalse($rule['stop_processing']);
        $this->assertCount(2, $rule['variant_ids']);
        $this->assertStringStartsWith('2026-12-31 23:59:59', $rule['ends_at'], 'a date-only end means the end of that day');

        $second = $this->rules()->create(self::ACTOR, ['name' => 'Diwali Special', 'scope' => 'order', 'action_type' => 'percentage_discount', 'action_value' => '5'])['record'];
        $this->assertSame('diwali-special-2', $second['handle']);
        $this->assertThrows(ConflictError::class, '/already uses this handle/', fn () => $this->rule(['handle' => 'diwali-special']));
    }

    public function test_validation(): void
    {
        $base = ['name' => 'V', 'scope' => 'order', 'action_type' => 'percentage_discount', 'action_value' => '10'];
        $make = fn (array $extra) => fn () => $this->rules()->create(self::ACTOR, array_merge($base, $extra));
        $this->assertThrows(ValidationError::class, '/Rule name is required/', $make(['name' => ' ']));
        $this->assertThrows(ValidationError::class, '/Scope must be one of/', $make(['scope' => 'cart']));
        $this->assertThrows(ValidationError::class, '/Action Type must be one of/', $make(['action_type' => 'bogus']));
        $this->assertThrows(ValidationError::class, '/Action Value is required/', $make(['action_value' => '-1']));
        $this->assertThrows(ValidationError::class, '/cannot exceed 100/', $make(['action_value' => '100.5']));
        $this->assertThrows(ValidationError::class, '/Unknown customer type/', $make(['customer_type' => 'martian']));
        $this->assertThrows(ValidationError::class, '/Ends At must be on or after/', $make(['starts_at' => '2026-12-10', 'ends_at' => '2026-12-09']));
        $this->assertThrows(ValidationError::class, '/Starts At must be a/', $make(['starts_at' => 'xx-yy']));
        $this->assertThrows(ValidationError::class, '/does not exist/', $make(['variant_ids' => ['11111111-1111-4111-8111-111111111111']]));
        $this->assertThrows(ValidationError::class, '/lower-case letters/', $make(['handle' => 'Bad Handle']));
        $this->rules()->create(self::ACTOR, array_merge($base, ['action_type' => 'fixed_discount', 'action_value' => '500']));
    }

    public function test_update_is_version_checked_replaces_targets_and_keeps_the_handle(): void
    {
        $v1 = $this->variant('Upd Product', 'A');
        $v2 = $this->variant('Upd Product', 'B');
        $rule = $this->rule(['variant_ids' => [$v1['id']], 'scope' => 'product']);
        $edited = $this->rules()->update(self::ACTOR, $rule['id'], $rule['version'], ['action_value' => '12.5', 'variant_ids' => [$v2['id']], 'campaign' => 'Spring']);
        $this->assertSame([$v2['id']], $edited['variant_ids']);
        $this->assertSame('12.5000', $edited['action_value']);
        $this->assertSame($rule['handle'], $edited['handle']);
        $this->assertSame($rule['version'] + 1, $edited['version']);
        $this->assertGreaterThanOrEqual($rule['rule_updated_at'], $edited['rule_updated_at']);

        $kept = $this->rules()->update(self::ACTOR, $rule['id'], $edited['version'], ['notes' => 'only notes']);
        $this->assertSame([$v2['id']], $kept['variant_ids'], 'targets are unchanged when not sent');
        $cleared = $this->rules()->update(self::ACTOR, $rule['id'], $kept['version'], ['variant_ids' => [], 'campaign' => '']);
        $this->assertSame([], $cleared['variant_ids']);
        $this->assertNull($cleared['campaign']);

        $this->assertThrows(ConcurrentEditError::class, '/changed by someone else/', fn () => $this->rules()->update(self::ACTOR, $rule['id'], 1, ['name' => 'Stale']));
        $this->assertThrows(ValidationError::class, '/cannot be changed/', fn () => $this->rules()->update(self::ACTOR, $rule['id'], $cleared['version'], ['handle' => 'other']));
        $audit = self::$db->table('audit_log')->where('entity_id', $rule['id'])->orderBy('id')->pluck('action')->all();
        $this->assertSame(['create', 'update', 'update', 'update'], $audit);
    }

    public function test_delete_removes_an_unused_rule_and_frees_the_handle(): void
    {
        $rule = $this->rule(['name' => 'Delete Me']);
        $deleted = $this->rules()->delete(self::ACTOR, $rule['id'], $rule['version']);
        $this->assertNotNull($deleted['deleted_at']);
        $this->assertNull($this->rules()->find($rule['id']));
        $again = $this->rule(['name' => 'Delete Me']);
        $this->assertSame($rule['handle'], $again['handle'], 'the handle of a deleted rule is free again');
    }

    private function customer(string $type = 'kiranam'): array
    {
        return (new CustomerService(self::$db))->create(self::ACTOR, ['display_name' => 'Buyer '.bin2hex(random_bytes(3)), 'customer_type' => $type])['record'];
    }

    public function test_decide_applies_the_live_rules_in_order(): void
    {
        $variant = $this->variant('Decide Product');
        $now = '2026-12-13 10:00:00.000';
        $this->rule(['name' => 'Decide Low', 'priority' => '20', 'action_value' => '5', 'customer_type' => 'kiranam']);
        $best = $this->rule(['name' => 'Decide First', 'priority' => '10', 'action_value' => '8', 'customer_type' => 'kiranam']);
        $this->rule(['name' => 'Decide Other Channel', 'priority' => '1', 'action_value' => '50', 'customer_type' => 'supermarket']);
        $this->rule(['name' => 'Decide Off', 'priority' => '2', 'active' => 'no', 'customer_type' => 'kiranam']);
        $ctx = ['customer' => ['customer_type' => 'kiranam', 'province' => 'Andhra Pradesh', 'zip' => '518002'], 'items' => [['variant_id' => $variant['id'], 'quantity' => 4, 'unit_price' => 50]], 'apply_scope' => true, 'apply_event' => false, 'now' => $now];
        $verdict = $this->service()->decide($ctx);
        $this->assertSame($best['id'], $verdict['rule']['id']);
        $this->assertSame('PERCENTAGE', $verdict['decision']['order']['value_type']);
        $this->assertEquals(16, $verdict['estimated'], '8 percent of 200');
        $names = array_column($verdict['applicable'], 'name');
        $this->assertSame(['Decide First', 'Decide Low'], array_values(array_filter($names, fn ($n) => str_starts_with($n, 'Decide '))));
        $this->assertSame([], array_filter($this->service()->decide(array_merge($ctx, ['apply_scope' => false]))['applicable']), 'with both toggles off nothing applies');
    }

    public function test_apply_logs_once_per_document_and_protects_the_rule(): void
    {
        $variant = $this->variant('Apply Product');
        $buyer = $this->customer();
        $rule = $this->rule(['name' => 'Apply Rule', 'priority' => '-100', 'action_value' => '10', 'customer_type' => 'kiranam', 'min_amount' => '100']);
        $ctx = ['customer' => ['id' => $buyer['id'], 'customer_type' => 'kiranam', 'province' => 'AP', 'zip' => '518002'], 'items' => [['variant_id' => $variant['id'], 'quantity' => 2, 'unit_price' => 100]], 'apply_scope' => true, 'apply_event' => false, 'now' => '2026-12-13 10:00:00.000'];

        $application = $this->service()->apply(self::ACTOR, 'DRAFT-1', $ctx);
        $this->assertSame($rule['id'], $application['rule_id']);
        $this->assertSame($rule['version'], $application['rule_version']);
        $this->assertSame($buyer['id'], $application['customer_id']);
        $this->assertEquals(20, $application['estimated_discount']);
        $this->assertSame('Apply Rule', $application['rule_snapshot']['name']);
        $this->assertSame('PERCENTAGE', $application['applied_discount']['order']['value_type']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $application['cart_signature']);

        $this->assertThrows(ConflictError::class, '/already recorded/', fn () => $this->service()->apply(self::ACTOR, 'DRAFT-1', $ctx));
        $this->assertThrows(ValidationError::class, '/No discount rule applies/', fn () => $this->service()->apply(self::ACTOR, 'DRAFT-2', array_merge($ctx, ['apply_scope' => false, 'apply_event' => false])));
        $this->assertThrows(ValidationError::class, '/does not apply/', fn () => $this->service()->apply(self::ACTOR, 'DRAFT-3', $ctx, '11111111-1111-4111-8111-111111111111'));
        $this->assertThrows(ValidationError::class, '/reference is required/', fn () => $this->service()->apply(self::ACTOR, ' ', $ctx));

        // an applied rule is deactivated, never deleted
        $result = $this->rules()->delete(self::ACTOR, $rule['id'], $rule['version']);
        $this->assertFalse($result['active']);
        $this->assertNull($result['deleted_at']);
        $this->assertStringContainsString('leela_discount_rule_applications', $this->failure(fn () => self::$db->statement("DELETE FROM leela_discount_rules WHERE id = '{$rule['id']}'")));
        $this->assertCount(1, $this->service()->applications($rule['id']));
    }

    public function test_attach_order_fills_the_reference_once_and_the_log_is_append_only(): void
    {
        $variant = $this->variant('Attach Product');
        $rule = $this->rule(['name' => 'Attach Rule', 'priority' => '-200']);
        $ctx = ['customer' => null, 'items' => [['variant_id' => $variant['id'], 'quantity' => 1, 'unit_price' => 100]], 'apply_scope' => true, 'now' => '2026-12-13 10:00:00.000'];
        $application = $this->service()->apply(self::ACTOR, 'DRAFT-ATTACH', $ctx, $rule['id']);
        $this->assertNull($application['order_ref']);

        $attached = $this->service()->attachOrder(self::ACTOR, $application['id'], 'ORD-1001');
        $this->assertSame('ORD-1001', $attached['order_ref']);
        $this->assertSame('ORD-1001', $this->service()->attachOrder(self::ACTOR, $application['id'], 'ORD-1001')['order_ref'], 'the same order again is a no-op');
        $this->assertThrows(ConflictError::class, '/another order/', fn () => $this->service()->attachOrder(self::ACTOR, $application['id'], 'ORD-2002'));

        $id = $application['id'];
        $this->assertStringContainsString('never deleted', $this->failure(fn () => self::$db->statement("DELETE FROM leela_discount_rule_applications WHERE id = '$id'")));
        $this->assertStringContainsString('immutable', $this->failure(fn () => self::$db->statement("UPDATE leela_discount_rule_applications SET estimated_discount = 1 WHERE id = '$id'")));
        $this->assertStringContainsString('immutable', $this->failure(fn () => self::$db->statement("UPDATE leela_discount_rule_applications SET order_ref = 'OTHER' WHERE id = '$id'")));
    }
}
