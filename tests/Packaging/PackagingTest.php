<?php

namespace Leela\Ops\Tests\Packaging;

use Leela\Ops\Articles\ArticleService;
use Leela\Ops\Packaging\PackagingJobService;
use Leela\Ops\Packaging\PackagingSpecService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

final class PackagingTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function specs(): PackagingSpecService
    {
        return new PackagingSpecService(self::$db);
    }

    private function jobs(): PackagingJobService
    {
        return new PackagingJobService(self::$db);
    }

    private function article(string $name, string $kind = 'packaging'): array
    {
        $values = $kind === 'raw' ? ['kind' => 'raw', 'name' => $name, 'fill_unit' => 'g'] : ['kind' => 'packaging', 'name' => $name];

        return (new ArticleService(self::$db))->create(self::ACTOR, $values)['record'];
    }

    private function spec(string $name, array $extra = []): array
    {
        return $this->specs()->create(self::ACTOR, array_merge(['name' => $name], $extra))['record'];
    }

    private function product(string $name): string
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        self::$db->table('leela_products')->insert(['id' => $id, 'name' => $name, 'handle' => strtolower(str_replace(' ', '-', $name)).'-'.substr($id, 0, 6), 'status' => 'active',
            'created_at' => '2026-12-12 00:00:00.000', 'created_by' => 't', 'updated_at' => '2026-12-12 00:00:00.000', 'updated_by' => 't']);

        return $id;
    }

    public function test_spec_codes_are_unique_among_live_specs(): void
    {
        $this->spec('Spec A', ['spec_code' => 'PS-1']);
        $this->assertThrows(ConflictError::class, '/already used/', fn () => $this->spec('Spec B', ['spec_code' => 'ps-1']));
    }

    public function test_only_one_active_spec_per_product(): void
    {
        $product = $this->product('Camphor Tin');
        $this->spec('Camphor v1', ['product_id' => $product, 'status' => 'active']);
        $this->assertThrows(ConflictError::class, '/already has an active packaging spec/', fn () => $this->spec('Camphor v2', ['product_id' => $product, 'status' => 'active']));
        $draft = $this->spec('Camphor v3', ['product_id' => $product]); // a draft is fine
        $this->assertSame('draft', $draft['status']);
    }

    public function test_components_replace_as_a_whole_and_roles_may_not_repeat(): void
    {
        $spec = $this->spec('Jar Spec');
        $jar = $this->article('Jar');
        $cap = $this->article('Cap');
        $label = $this->article('Label X');
        $result = $this->specs()->setComponents(self::ACTOR, $spec['id'], $spec['version'], [
            ['role' => 'primary_container', 'article_id' => $jar['id'], 'qty' => 1],
            ['role' => 'closure', 'article_id' => $cap['id'], 'qty' => 1],
            ['role' => 'other', 'article_id' => $label['id'], 'qty' => '2'],
        ]);
        $this->assertCount(3, $result['components']);
        $this->assertSame(2, $result['version']);
        $again = $this->specs()->setComponents(self::ACTOR, $spec['id'], 2, [['role' => 'carton', 'article_id' => $jar['id'], 'qty' => '0.5']]);
        $this->assertCount(1, $again['components']);
        $this->assertThrows(ConflictError::class, '/used more than once/', fn () => $this->specs()->setComponents(self::ACTOR, $spec['id'], 3, [
            ['role' => 'closure', 'article_id' => $cap['id'], 'qty' => 1], ['role' => 'closure', 'article_id' => $jar['id'], 'qty' => 1],
        ]));
        $this->assertThrows(ConcurrentEditError::class, '/changed by someone else/', fn () => $this->specs()->setComponents(self::ACTOR, $spec['id'], 1, []));
    }

    public function test_the_database_refuses_two_components_for_one_slot(): void
    {
        $spec = $this->spec('Slot Spec');
        $a = $this->article('Slot A');
        $b = $this->article('Slot B');
        $insert = fn (string $article) => self::$db->statement(
            "INSERT INTO leela_packaging_spec_components (id, spec_id, role, article_id, qty) VALUES (UUID(), '{$spec['id']}', 'closure', '$article', 1)"
        );
        $insert($a['id']);
        $this->assertStringContainsString('Duplicate', $this->failure(fn () => $insert($b['id'])));
    }

    public function test_only_packaging_articles_can_be_components(): void
    {
        $spec = $this->spec('Wrong Kind Spec');
        $raw = $this->article('Raw Thing', 'raw');
        $this->assertThrows(ValidationError::class, '/not a packaging article/', fn () => $this->specs()->setComponents(self::ACTOR, $spec['id'], $spec['version'], [['role' => 'insert', 'article_id' => $raw['id'], 'qty' => 1]]));
    }

    public function test_an_article_used_in_a_live_spec_cannot_be_deleted(): void
    {
        $spec = $this->spec('Used Spec');
        $jar = $this->article('Used Jar');
        $this->specs()->setComponents(self::ACTOR, $spec['id'], $spec['version'], [['role' => 'primary_container', 'article_id' => $jar['id'], 'qty' => 1]]);
        $this->assertThrows(ConflictError::class, '/used in 1 packaging spec/', fn () => (new ArticleService(self::$db))->delete(self::ACTOR, $jar['id'], $jar['version']));
    }

    public function test_job_references_are_unique_and_times_must_be_in_order(): void
    {
        $job = $this->jobs()->create(self::ACTOR, ['job_ref' => 'PJ-100', 'planned_qty' => 50, 'start_at' => '2026-12-12 09:00', 'end_at' => '2026-12-12 11:00'])['record'];
        $this->assertSame(50, $job['planned_qty']);
        $this->assertSame('planned', $job['status']);
        $this->assertThrows(ConflictError::class, '/already used/', fn () => $this->jobs()->create(self::ACTOR, ['job_ref' => 'pj-100']));
        $this->assertThrows(ValidationError::class, '/End time cannot be before/', fn () => $this->jobs()->create(self::ACTOR, ['job_ref' => 'PJ-101', 'start_at' => '2026-12-12 11:00', 'end_at' => '2026-12-12 09:00']));
        $this->assertStringContainsString('leela_packaging_jobs_time_ck', $this->failure(fn () => self::$db->statement(
            "UPDATE leela_packaging_jobs SET start_at = '2026-12-12 12:00:00', end_at = '2026-12-12 08:00:00' WHERE id = '{$job['id']}'"
        )));
    }

    public function test_a_job_can_follow_a_spec_and_the_spec_cannot_be_hard_deleted(): void
    {
        $spec = $this->spec('Job Spec');
        $this->jobs()->create(self::ACTOR, ['job_ref' => 'PJ-200', 'spec_id' => $spec['id']]);
        $this->assertStringContainsString('foreign key', strtolower($this->failure(fn () => self::$db->statement("DELETE FROM leela_packaging_specs WHERE id = '{$spec['id']}'"))));
    }

    public function test_variance_cost_may_be_negative_but_actual_cost_may_not(): void
    {
        $job = $this->jobs()->create(self::ACTOR, ['job_ref' => 'PJ-300', 'variance_cost' => '-12.5', 'actual_packaging_cost' => '100'])['record'];
        $this->assertSame('-12.5000', $job['variance_cost']);
        $this->assertThrows(ValidationError::class, '/Actual Packaging Cost/', fn () => $this->jobs()->update(self::ACTOR, $job['id'], $job['version'], ['actual_packaging_cost' => '-1']));
    }
}
