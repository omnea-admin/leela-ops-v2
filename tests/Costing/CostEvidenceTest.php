<?php

namespace Leela\Ops\Tests\Costing;

use Leela\Ops\Articles\ArticleService;
use Leela\Ops\Costing\CostEvidenceService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

final class CostEvidenceTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function evidence(): CostEvidenceService
    {
        return new CostEvidenceService(self::$db);
    }

    private function raw(string $name): array
    {
        return (new ArticleService(self::$db))->create(self::ACTOR, ['kind' => 'raw', 'name' => $name, 'fill_unit' => 'g'])['record'];
    }

    public function test_an_estimate_is_recorded_and_audited(): void
    {
        $article = $this->raw('Estimate Item');
        $estimate = $this->evidence()->addEstimate(self::ACTOR, ['article_id' => $article['id'], 'cost_per_kg' => '420.5', 'valid_from' => '2026-12-01', 'source' => 'quote', 'supplier_name' => 'Acme']);
        $this->assertSame('420.5000', $estimate['cost_per_kg']);
        $this->assertNull($estimate['voided_at']);
        $this->assertSame(1, self::$db->table('audit_log')->where('entity_id', $estimate['id'])->where('action', 'create')->count());
        $this->assertCount(1, $this->evidence()->estimates($article['id']));
    }

    public function test_only_raw_articles_have_a_cost_per_kg(): void
    {
        $jar = (new ArticleService(self::$db))->create(self::ACTOR, ['kind' => 'packaging', 'name' => 'Cost Jar'])['record'];
        $this->assertThrows(ValidationError::class, '/not a raw item/', fn () => $this->evidence()->addEstimate(self::ACTOR, ['article_id' => $jar['id'], 'cost_per_kg' => '1', 'valid_from' => '2026-12-01', 'source' => 'estimate']));
    }

    public function test_an_estimate_is_voided_once_with_who_and_why(): void
    {
        $article = $this->raw('Void Item');
        $estimate = $this->evidence()->addEstimate(self::ACTOR, ['article_id' => $article['id'], 'cost_per_kg' => '10', 'valid_from' => '2026-12-01', 'source' => 'estimate']);
        $this->assertThrows(ValidationError::class, '/reason is required/', fn () => $this->evidence()->voidEstimate('user-2', $estimate['id'], '  '));
        $voided = $this->evidence()->voidEstimate('user-2', $estimate['id'], 'typed the wrong price');
        $this->assertNotNull($voided['voided_at']);
        $this->assertSame('user-2', $voided['voided_by']);
        $this->assertThrows(ConflictError::class, '/already voided/', fn () => $this->evidence()->voidEstimate('user-2', $estimate['id'], 'again'));
        $this->assertCount(0, $this->evidence()->estimates($article['id']));
        $this->assertCount(1, $this->evidence()->estimates($article['id'], true));
    }

    public function test_the_database_makes_estimates_append_only(): void
    {
        $article = $this->raw('Append Item');
        $estimate = $this->evidence()->addEstimate(self::ACTOR, ['article_id' => $article['id'], 'cost_per_kg' => '10', 'valid_from' => '2026-12-01', 'source' => 'estimate']);
        $this->assertStringContainsString('append-only', $this->failure(fn () => self::$db->statement("DELETE FROM leela_article_cost_estimates WHERE id = '{$estimate['id']}'")));
        $this->assertStringContainsString('can only be voided', $this->failure(fn () => self::$db->statement("UPDATE leela_article_cost_estimates SET cost_per_kg = 99 WHERE id = '{$estimate['id']}'")));
        $this->assertStringContainsString('only the void fields', $this->failure(fn () => self::$db->statement(
            "UPDATE leela_article_cost_estimates SET cost_per_kg = 99, voided_at = NOW(3), voided_by = 'x', void_reason = 'y' WHERE id = '{$estimate['id']}'"
        )));
    }

    public function test_a_trip_and_its_receipt_lines_are_recorded_together(): void
    {
        $a = $this->raw('Trip Item A');
        $b = $this->raw('Trip Item B');
        $trip = $this->evidence()->recordTrip(self::ACTOR, ['trip_date' => '2026-12-05', 'trip_cost' => '1,500', 'vehicle_ref' => 'AP21X1234'], [
            ['article_id' => $a['id'], 'qty_kg' => '100', 'price_per_kg' => '55.5', 'invoice_no' => 'INV-1'],
            ['article_id' => $b['id'], 'qty_kg' => '20.5', 'price_per_kg' => '300'],
        ]);
        $this->assertSame('1500.00', $trip['trip_cost']);
        $this->assertCount(2, $trip['lines']);
        $this->assertSame([1, 2], array_map(fn ($l) => (int) $l['line_no'], $trip['lines']));
        $this->assertCount(1, $this->evidence()->receipts($a['id']));
    }

    public function test_a_bad_line_rolls_the_whole_trip_back(): void
    {
        $a = $this->raw('Rollback Item');
        $before = self::$db->table('leela_inbound_trips')->count();
        $this->assertThrows(ValidationError::class, '/does not exist/', fn () => $this->evidence()->recordTrip(self::ACTOR, ['trip_date' => '2026-12-05'], [
            ['article_id' => $a['id'], 'qty_kg' => '1', 'price_per_kg' => '1'],
            ['article_id' => '11111111-1111-4111-8111-111111111111', 'qty_kg' => '1', 'price_per_kg' => '1'],
        ]));
        $this->assertSame($before, self::$db->table('leela_inbound_trips')->count());
    }

    public function test_voiding_a_trip_hides_its_receipts_and_lines_never_change(): void
    {
        $a = $this->raw('Trip Void Item');
        $trip = $this->evidence()->recordTrip(self::ACTOR, ['trip_date' => '2026-12-06', 'trip_cost' => 0], [['article_id' => $a['id'], 'qty_kg' => '5', 'price_per_kg' => '10']]);
        $this->assertStringContainsString('append-only', $this->failure(fn () => self::$db->statement("UPDATE leela_article_receipts SET qty_kg = 9 WHERE trip_id = '{$trip['id']}'")));
        $this->assertStringContainsString('append-only', $this->failure(fn () => self::$db->statement("DELETE FROM leela_article_receipts WHERE trip_id = '{$trip['id']}'")));
        $this->evidence()->voidTrip(self::ACTOR, $trip['id'], 'duplicate entry');
        $this->assertCount(0, $this->evidence()->receipts($a['id']));
        $this->assertNotNull($this->evidence()->trip($trip['id'])['voided_at']);
    }

    public function test_a_trip_needs_at_least_one_line(): void
    {
        $this->assertThrows(ValidationError::class, '/at least one receipt line/', fn () => $this->evidence()->recordTrip(self::ACTOR, ['trip_date' => '2026-12-05'], []));
    }
}
