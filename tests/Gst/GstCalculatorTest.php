<?php

namespace Leela\Ops\Tests\Gst;

use Leela\Ops\Gst\GstCalculator as G;
use PHPUnit\Framework\TestCase;

/** Pure tests: no database. Values were checked against leela-ops app/services/gst/compute.js. */
final class GstCalculatorTest extends TestCase
{
    public function test_rounding_matches_javascript(): void
    {
        $this->assertSame(1.01, G::round2(1.005));
        $this->assertSame(-1.0, G::round2(-1.005));
        $this->assertSame(0.0, G::round2(''));
        $this->assertSame('-12.05', G::paiseText(-1205));
        $this->assertSame('0.07', G::paiseText(7));
    }

    public function test_line_tax(): void
    {
        // Intra-state (Andhra Pradesh, 37), taxes included at 5%.
        $this->assertSame(['taxableValue' => 100.0, 'totalTax' => 5.0, 'igst' => 0.0, 'cgst' => 2.5, 'sgst' => 2.5], G::lineTax(105, '5', true, 'taxable', '37'));
        // Inter-state, taxes on top.
        $this->assertSame(['taxableValue' => 100.0, 'totalTax' => 18.0, 'igst' => 18.0, 'cgst' => 0.0, 'sgst' => 0.0], G::lineTax(100, 18, false, 'Taxable', '29'));
        // Odd paise split: cgst gets the rounded half, sgst the rest.
        $this->assertSame(['taxableValue' => 100.0, 'totalTax' => 0.05, 'igst' => 0.0, 'cgst' => 0.03, 'sgst' => 0.02], G::lineTax(100, '0.05', false, 'taxable', ''));
        foreach (['exempt', 'nil_rated', 'non-gst', 'zero-rated', '', 'weird'] as $treatment) {
            $this->assertSame(0.0, G::lineTax(100, '18', false, $treatment, '37')['totalTax'], $treatment);
        }
        $this->assertSame(0.0, G::lineTax(100, 'abc', false, 'taxable', '37')['totalTax']);
    }

    public function test_place_of_supply(): void
    {
        $this->assertSame(['code' => '29', 'label' => '29 - Karnataka', 'source' => 'Order override'], G::placeOfSupply(['place_of_supply' => '29 - Karnataka', 'shipping_province' => 'Telangana']));
        $this->assertSame(['code' => '36', 'label' => '36 - Telangana', 'source' => 'Shipping address'], G::placeOfSupply(['shipping_province' => 'Telangana']));
        $this->assertSame('Customer default address', G::placeOfSupply(['shipping_province' => 'Nowhere', 'customer' => ['default_province' => 'Goa']])['source']);
        $this->assertSame(['code' => '', 'label' => '—', 'source' => 'Unknown'], G::placeOfSupply([]));
    }

    public function test_periods_are_kolkata_calendar_months(): void
    {
        $this->assertSame('2026-12', G::periodOf('2026-11-30T18:30:00Z'));
        $this->assertSame('2026-11', G::periodOf('2026-11-30T18:29:59Z'));
        $this->assertSame('2026-12-01', G::businessDayOf('2026-11-30T18:30:00Z'));
        $bounds = G::periodBounds('2026-11');
        $this->assertSame('2026-10-31 18:30:00', $bounds['start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 18:30:00', $bounds['end']->format('Y-m-d H:i:s'));
        $this->assertFalse(G::periodHasEnded('2026-11', new \DateTimeImmutable('2026-11-30T18:29:00Z')));
        $this->assertTrue(G::periodHasEnded('2026-11', new \DateTimeImmutable('2026-11-30T18:30:00Z')));
        $this->assertFalse(G::isValidPeriod('2026-13'));
    }

    public function test_lines_and_totals(): void
    {
        $orders = [
            ['id' => 'o1', 'name' => '#1', 'created_at' => '2026-11-05T10:00:00+05:30', 'taxes_included' => true, 'total' => 210, 'shipping_province' => 'Andhra Pradesh',
                'customer' => ['id' => 'c1', 'name' => 'Shop', 'gstin' => '37ABCDE1234F1Z5'],
                'lines' => [
                    ['id' => 'l1', 'name' => 'Turmeric', 'quantity' => 2, 'gross' => 105, 'product' => ['id' => 'p1', 'title' => 'Turmeric', 'hsn' => '0910', 'gst_rate' => '5', 'gst_treatment' => 'taxable']],
                    ['id' => 'l2', 'name' => 'Rice', 'quantity' => 1, 'gross' => 105, 'product' => ['id' => 'p2', 'title' => 'Rice', 'hsn' => '1006', 'gst_rate' => '', 'gst_treatment' => 'exempt']],
                ]],
            ['id' => 'o2', 'name' => '#2', 'created_at' => '2026-11-06T10:00:00Z', 'taxes_included' => false, 'total' => 118, 'place_of_supply' => '29 - Karnataka', 'customer' => null,
                'lines' => [['id' => 'l3', 'name' => 'Chilli', 'quantity' => 1, 'gross' => 100, 'product' => ['id' => 'p3', 'title' => 'Chilli', 'hsn' => '0904', 'gst_rate' => 18, 'gst_treatment' => 'taxable']]]],
        ];
        $lines = G::lines($orders);
        $this->assertCount(3, $lines);
        $this->assertSame('2026-11-05T04:30:00.000Z', $lines[0]['orderCreatedAt']);
        $this->assertTrue($lines[0]['isB2B']);
        $this->assertSame('Guest', $lines[2]['customerName']);
        $this->assertSame(18.0, $lines[2]['igst']);

        $totals = G::periodTotals($lines, 2);
        $this->assertSame(['gross' => '310.00', 'taxableValue' => '305.00', 'igst' => '18.00', 'cgst' => '2.50', 'sgst' => '2.50', 'totalTax' => '23.00'], $totals['overall']);
        $this->assertSame(3, $totals['lineCount']);
        $this->assertSame(2, $totals['invoiceCount']);
        // As in the Node version, B2B rows include the B2B customer's exempt line (grouped by rate).
        $this->assertSame(['rows' => 2, 'invoices' => 1, 'taxableValue' => '205.00', 'igst' => '0.00', 'cgst' => '2.50', 'sgst' => '2.50'], $totals['sections']['b2b']);
        $this->assertSame(['rows' => 1, 'supplyValue' => '105.00'], $totals['sections']['nilExempt']);
        $this->assertSame(['0904', '0910', '1006'], array_column($totals['sections']['hsnSummary'], 'hsn'));
    }
}
