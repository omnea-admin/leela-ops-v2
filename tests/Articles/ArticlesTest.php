<?php

namespace Leela\Ops\Tests\Articles;

use Leela\Ops\Articles\ArticleService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

final class ArticlesTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function service(): ArticleService
    {
        return new ArticleService(self::$db);
    }

    private function raw(string $name, array $extra = []): array
    {
        return $this->service()->create(self::ACTOR, array_merge(['kind' => 'raw', 'name' => $name, 'fill_unit' => 'g'], $extra))['record'];
    }

    private function packaging(string $name, array $extra = []): array
    {
        return $this->service()->create(self::ACTOR, array_merge(['kind' => 'packaging', 'name' => $name], $extra))['record'];
    }

    public function test_raw_article_is_stored_with_its_detail_row(): void
    {
        $item = $this->raw('  Kumkuma   Powder ', ['code' => 'RAW-KUM', 'unit' => 'kg', 'gst_percent' => '5', 'fill_loss_pct' => '1.5']);
        $this->assertSame('Kumkuma Powder', $item['name']);
        $this->assertSame('raw', $item['kind']);
        $this->assertSame('g', $item['fill_unit']);
        $this->assertSame('1.50', $item['fill_loss_pct']);
        $this->assertSame(1, $item['version']);
        $this->assertSame($item, $this->service()->find($item['id']));
        $this->assertSame(1, self::$db->table('leela_raw_articles')->where('article_id', $item['id'])->count());
        $this->assertSame(0, self::$db->table('leela_packaging_articles')->where('article_id', $item['id'])->count());
        $this->assertSame(1, self::$db->table('audit_log')->where('entity_id', $item['id'])->where('action', 'create')->count());
    }

    public function test_packaging_article_is_stored_with_its_detail_row(): void
    {
        $item = $this->packaging('Jar 100 ml', ['packaging_type' => 'jar', 'moq' => '1,000', 'purchase_cost' => '12.5', 'current_stock' => 40]);
        $this->assertSame('packaging', $item['kind']);
        $this->assertSame(1000, (int) $item['moq']);
        $this->assertSame('12.5000', $item['purchase_cost']);
        $this->assertSame(1, self::$db->table('leela_packaging_articles')->where('article_id', $item['id'])->count());
    }

    public function test_volume_fill_needs_a_density(): void
    {
        $this->assertThrows(ValidationError::class, '/Density is required/', fn () => $this->raw('Sesame Oil', ['fill_unit' => 'ml']));
        $oil = $this->raw('Sesame Oil 2', ['fill_unit' => 'ml', 'density_kg_per_l' => '0.92']);
        $this->assertSame('0.9200', $oil['density_kg_per_l']);
    }

    public function test_kind_specific_fields_are_refused_on_the_other_kind(): void
    {
        $this->assertThrows(ValidationError::class, '/does not apply to a raw article/', fn () => $this->raw('Camphor', ['moq' => 5]));
        $this->assertThrows(ValidationError::class, '/does not apply to a packaging article/', fn () => $this->packaging('Cap', ['fill_unit' => 'g']));
    }

    public function test_names_are_unique_per_kind_ignoring_case_and_spacing_and_codes_across_kinds(): void
    {
        $this->raw('Rose Water', ['code' => 'RW-1']);
        $this->assertThrows(ConflictError::class, '/already exists/', fn () => $this->raw('  rose   WATER'));
        $this->packaging('Rose Water'); // the same name is fine for the other kind
        $this->assertThrows(ConflictError::class, '/already used/', fn () => $this->packaging('Other Cap', ['code' => 'rw-1']));
        $this->assertStringContainsString('Duplicate', $this->failure(fn () => self::$db->statement(
            "INSERT INTO leela_articles (id, kind, name, status, created_at, created_by, updated_at, updated_by) VALUES (UUID(), 'raw', 'rose water', 'active', NOW(3), 't', NOW(3), 't')"
        )));
    }

    public function test_a_deleted_articles_name_and_code_can_be_reused(): void
    {
        $first = $this->raw('Sandal Paste', ['code' => 'SP-1']);
        $this->service()->delete(self::ACTOR, $first['id'], $first['version']);
        $this->assertNull($this->service()->find($first['id']));
        $again = $this->raw('Sandal Paste', ['code' => 'SP-1']);
        $this->assertNotSame($first['id'], $again['id']);
    }

    public function test_update_changes_master_and_detail_and_bumps_the_version(): void
    {
        $item = $this->packaging('Bottle 500 ml', ['moq' => 10]);
        $updated = $this->service()->update(self::ACTOR, $item['id'], $item['version'], ['moq' => '20', 'notes' => 'amber glass']);
        $this->assertSame(20, (int) $updated['moq']);
        $this->assertSame('amber glass', $updated['notes']);
        $this->assertSame(2, $updated['version']);
        $this->assertSame(1, self::$db->table('audit_log')->where('entity_id', $item['id'])->where('action', 'update')->count());
    }

    public function test_a_detail_only_change_still_bumps_the_version(): void
    {
        $item = $this->raw('Resin');
        $updated = $this->service()->update(self::ACTOR, $item['id'], $item['version'], ['fill_loss_pct' => '2']);
        $this->assertSame('2.00', $updated['fill_loss_pct']);
        $this->assertSame(2, $updated['version']);
    }

    public function test_a_stale_version_is_refused(): void
    {
        $item = $this->raw('Camphor Block');
        $this->service()->update(self::ACTOR, $item['id'], $item['version'], ['notes' => 'first']);
        $this->assertThrows(ConcurrentEditError::class, '/changed by someone else/', fn () => $this->service()->update(self::ACTOR, $item['id'], $item['version'], ['notes' => 'second']));
    }

    public function test_the_kind_cannot_change(): void
    {
        $item = $this->raw('Fixed Kind');
        $this->assertThrows(ValidationError::class, '/cannot be changed/', fn () => $this->service()->update(self::ACTOR, $item['id'], $item['version'], ['kind' => 'packaging']));
    }

    public function test_create_is_idempotent_on_the_client_request_id(): void
    {
        $values = ['kind' => 'raw', 'name' => 'Idempotent Oil', 'fill_unit' => 'g'];
        $first = $this->service()->create(self::ACTOR, $values, 'request-12345678');
        $second = $this->service()->create(self::ACTOR, $values, 'request-12345678');
        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['record']['id'], $second['record']['id']);
    }

    public function test_the_database_refuses_bad_rows_when_the_service_is_bypassed(): void
    {
        $item = $this->raw('Bypass Raw');
        $this->assertStringContainsString('leela_raw_articles_density_required_ck', $this->failure(fn () => self::$db->statement(
            "UPDATE leela_raw_articles SET fill_unit = 'ml', density_kg_per_l = NULL WHERE article_id = '{$item['id']}'"
        )));
        $this->assertStringContainsString('leela_articles_gst_check', $this->failure(fn () => self::$db->statement(
            "UPDATE leela_articles SET gst_percent = 101 WHERE id = '{$item['id']}'"
        )));
        $this->assertStringContainsString('leela_articles_name_check', $this->failure(fn () => self::$db->statement(
            "UPDATE leela_articles SET name = '  ' WHERE id = '{$item['id']}'"
        )));
    }

    public function test_search_and_kind_filter(): void
    {
        $this->raw('Findable Turmeric');
        $this->packaging('Findable Label');
        $all = $this->service()->list('findable');
        $this->assertCount(2, $all['rows']);
        $raw = $this->service()->list('findable', null, 50, null, ['kind' => 'raw']);
        $this->assertCount(1, $raw['rows']);
        $this->assertSame('raw', $raw['rows'][0]['kind']);
    }
}
