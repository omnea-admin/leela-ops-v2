<?php

namespace Leela\Ops\Tests\Discounts;

use Leela\Ops\Discounts\DiscountEvaluator as E;
use PHPUnit\Framework\TestCase;

/** The evaluator rules of leela-ops evaluate.js, without a database. */
final class DiscountEvaluatorTest extends TestCase
{
    private const NOW = '2026-12-13 10:00:00.000';

    private function rule(array $extra = []): array
    {
        return array_merge([
            'id' => 'r1', 'name' => 'Festival', 'scope' => 'order', 'campaign' => null, 'priority' => 100, 'active' => true,
            'starts_at' => null, 'ends_at' => null, 'customer_type' => null, 'variant_ids' => [], 'min_qty' => null, 'min_amount' => null,
            'place_of_supply' => [], 'pin_codes' => [], 'action_type' => 'percentage_discount', 'action_value' => '10.0000',
            'notes' => null, 'rule_updated_at' => '2026-12-01 00:00:00.000',
        ], $extra);
    }

    private function ctx(array $extra = []): array
    {
        return array_merge([
            'customer' => ['customer_type' => 'kiranam', 'province' => 'Andhra Pradesh', 'zip' => '518002'],
            'items' => [['variant_id' => 'v1', 'quantity' => 2, 'unit_price' => 100], ['variant_id' => 'v2', 'quantity' => 1, 'unit_price' => 50]],
            'apply_scope' => true, 'apply_event' => false, 'now' => self::NOW,
        ], $extra);
    }

    public function test_active_window_and_category_toggle(): void
    {
        $this->assertTrue(E::isApplicable($this->rule(), $this->ctx()));
        $this->assertFalse(E::isApplicable($this->rule(['active' => false]), $this->ctx()));
        $this->assertFalse(E::isApplicable($this->rule(['starts_at' => '2026-12-14 00:00:00.000']), $this->ctx()));
        $this->assertFalse(E::isApplicable($this->rule(['ends_at' => '2026-12-12 23:59:59.999']), $this->ctx()));
        $this->assertTrue(E::isApplicable($this->rule(['starts_at' => '2026-12-13 10:00:00.000', 'ends_at' => '2026-12-13 10:00:00.000']), $this->ctx()), 'both ends are inclusive');
        $event = $this->rule(['campaign' => 'Diwali']);
        $this->assertFalse(E::isApplicable($event, $this->ctx()), 'an event rule needs the event toggle');
        $this->assertTrue(E::isApplicable($event, $this->ctx(['apply_scope' => false, 'apply_event' => true])));
        $this->assertFalse(E::isApplicable($this->rule(), $this->ctx(['apply_scope' => false, 'apply_event' => true])), 'a scope rule needs the scope toggle');
    }

    public function test_customer_type_place_and_pin_filters(): void
    {
        $typed = $this->rule(['customer_type' => 'Kiranam']);
        $this->assertTrue(E::isApplicable($typed, $this->ctx()), 'case-insensitive');
        $this->assertFalse(E::isApplicable($typed, $this->ctx(['customer' => ['customer_type' => 'supermarket', 'province' => '', 'zip' => '']])));
        $this->assertFalse(E::isApplicable($typed, $this->ctx(['customer' => null])), 'a rule with a type never matches a customer without one');
        $this->assertTrue(E::isApplicable($this->rule(['place_of_supply' => ['andhra pradesh']]), $this->ctx()));
        $this->assertFalse(E::isApplicable($this->rule(['place_of_supply' => ['Telangana']]), $this->ctx()));
        $this->assertTrue(E::isApplicable($this->rule(['pin_codes' => ['518001', '518002']]), $this->ctx()));
        $this->assertFalse(E::isApplicable($this->rule(['pin_codes' => ['518001']]), $this->ctx()));
    }

    public function test_targets_minimum_quantity_and_amount(): void
    {
        $product = $this->rule(['scope' => 'product', 'variant_ids' => ['v9']]);
        $this->assertFalse(E::isApplicable($product, $this->ctx()), 'no cart line is targeted');
        $this->assertTrue(E::isApplicable($this->rule(['scope' => 'product', 'variant_ids' => ['v2']]), $this->ctx()));
        $this->assertTrue(E::isApplicable($this->rule(['scope' => 'product']), $this->ctx()), 'no targets means every line');
        $this->assertTrue(E::isApplicable($this->rule(['min_qty' => 3]), $this->ctx()));
        $this->assertFalse(E::isApplicable($this->rule(['min_qty' => 4]), $this->ctx()));
        $this->assertTrue(E::isApplicable($this->rule(['min_amount' => '250.00']), $this->ctx()));
        $this->assertFalse(E::isApplicable($this->rule(['min_amount' => '250.01']), $this->ctx()));
    }

    public function test_order_is_priority_then_newest_then_id_and_auto_select_skips_stored_only_actions(): void
    {
        $rules = [
            $this->rule(['id' => 'c', 'priority' => 100, 'rule_updated_at' => '2026-12-01 00:00:00.000']),
            $this->rule(['id' => 'b', 'priority' => 100, 'rule_updated_at' => '2026-12-05 00:00:00.000']),
            $this->rule(['id' => 'a', 'priority' => 50, 'action_type' => 'price_override']),
            $this->rule(['id' => 'z', 'priority' => 100, 'rule_updated_at' => '2026-12-05 00:00:00.000']),
        ];
        $applicable = E::applicableRules($rules, $this->ctx());
        $this->assertSame(['a', 'b', 'z', 'c'], array_column($applicable, 'id'));
        $this->assertSame('b', E::autoSelect($applicable)['id'], 'the price override is stored only');
        $this->assertNull(E::autoSelect([$rules[2]]));
    }

    public function test_discounts_for_order_and_product_scope(): void
    {
        $items = $this->ctx()['items'];
        $order = E::discountFor($this->rule(), $items);
        $this->assertSame('PERCENTAGE', $order['order']['value_type']);
        $this->assertSame([], $order['lines']);
        $this->assertNull(E::discountFor($this->rule(['action_value' => '0']), $items)['order'], 'a value of 0 applies nothing');

        $product = E::discountFor($this->rule(['scope' => 'product', 'variant_ids' => ['v2'], 'action_type' => 'fixed_discount', 'action_value' => '5', 'name' => 'Mini deal', 'notes' => "[Legacy] imported\nLoyal buyers"]), $items);
        $this->assertSame(['v2'], array_keys($product['lines']));
        $this->assertSame('FIXED_AMOUNT', $product['lines']['v2']['value_type']);
        $this->assertSame('Mini deal', $product['lines']['v2']['title']);
        $this->assertSame('Loyal buyers', $product['lines']['v2']['description']);
        $this->assertNull(E::discountFor($this->rule(['action_type' => 'free_quantity']), $items)['order']);
    }

    public function test_estimate_applies_line_discounts_before_the_order_discount(): void
    {
        $items = $this->ctx()['items']; // 2 x 100 + 1 x 50 = 250
        $this->assertEquals(25, E::estimateDiscount(E::discountFor($this->rule(), $items), $items));
        $line = E::discountFor($this->rule(['scope' => 'product', 'variant_ids' => ['v1'], 'action_type' => 'fixed_discount', 'action_value' => '15']), $items);
        $this->assertEquals(30, E::estimateDiscount($line, $items), '15 off each of 2 units');
        $both = ['rule_id' => 'x', 'order' => ['value_type' => 'PERCENTAGE', 'value' => 10.0], 'lines' => $line['lines']];
        $this->assertEquals(52, E::estimateDiscount($both, $items), '30 on the lines, then 10 percent of the remaining 220');
        $huge = E::discountFor($this->rule(['action_type' => 'fixed_discount', 'action_value' => '9999']), $items);
        $this->assertEquals(250, E::estimateDiscount($huge, $items), 'never more than the subtotal');
    }

    public function test_diff_and_signature(): void
    {
        $a = E::discountFor($this->rule(), $this->ctx()['items']);
        $this->assertSame([], E::diffDecisions($a, $a));
        $b = E::discountFor($this->rule(['id' => 'r2', 'action_value' => '12']), $this->ctx()['items']);
        $this->assertSame(['rule', 'order_discount'], array_column(E::diffDecisions($a, $b), 'field'));

        $sig = E::cartSignature($this->ctx());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $sig);
        $reordered = $this->ctx(['items' => array_reverse($this->ctx()['items'])]);
        $this->assertSame($sig, E::cartSignature($reordered), 'line order does not matter');
        $this->assertNotSame($sig, E::cartSignature($this->ctx(['apply_event' => true])));
    }
}
