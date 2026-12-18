<?php

namespace Leela\Ops\Tests\Gst;

use Illuminate\Support\Str;
use Leela\Ops\Gst\GstOrderSource;
use Leela\Ops\Gst\GstPeriodError;
use Leela\Ops\Gst\GstPeriodService;
use Leela\Ops\Tests\DatabaseTestCase;

final class GstPeriodsTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private const ADMIN = 'admin-1';

    /** Orders in memory, filtered by created_at like the real source. */
    private function source(array $orders, int &$reads = 0): GstOrderSource
    {
        return new class($orders, $reads) implements GstOrderSource
        {
            public function __construct(private array $orders, private int &$reads) {}

            public function ordersCreatedBetween(\DateTimeImmutable $start, \DateTimeImmutable $end): iterable
            {
                $this->reads++;

                return array_values(array_filter($this->orders, function ($o) use ($start, $end) {
                    $at = new \DateTimeImmutable($o['created_at']);

                    return $at >= $start && $at < $end;
                }));
            }
        };
    }

    private function order(string $createdAt, float $gross, string $rate = '5', ?string $gstin = null): array
    {
        return ['id' => (string) Str::uuid(), 'name' => '#'.random_int(1000, 99999), 'created_at' => $createdAt, 'taxes_included' => true, 'total' => $gross,
            'shipping_province' => 'Andhra Pradesh', 'customer' => ['id' => (string) Str::uuid(), 'name' => 'Shop', 'gstin' => $gstin],
            'lines' => [['id' => (string) Str::uuid(), 'name' => 'Turmeric', 'quantity' => 1, 'gross' => $gross,
                'product' => ['id' => 'p1', 'title' => 'Turmeric', 'hsn' => '0910', 'gst_rate' => $rate, 'gst_treatment' => 'taxable']]]];
    }

    private function service(): GstPeriodService
    {
        return new GstPeriodService(self::$db, fn (string $actor) => $actor === self::ADMIN);
    }

    private function after(string $period): \DateTimeImmutable
    {
        return new \DateTimeImmutable($period.'-01T00:00:00Z');
    }

    public function test_an_open_period_is_live_and_a_locked_one_is_the_snapshot(): void
    {
        $orders = [$this->order('2026-10-05T10:00:00Z', 105), $this->order('2026-10-31T18:29:00Z', 210, '12', '37ABCDE1234F1Z5'),
            $this->order('2026-10-31T18:30:00Z', 999)]; // the last is November in Kolkata
        $reads = 0;
        $source = $this->source($orders, $reads);
        $live = $this->service()->report('2026-10', $source);
        $this->assertSame('live', $live['source']);
        $this->assertCount(2, $live['lines']);

        $this->assertThrows(GstPeriodError::class, '/has not ended/', fn () => $this->service()->lock(self::ACTOR, '2026-10', $source, now: new \DateTimeImmutable('2026-10-31T18:00:00Z')));
        $hash = GstPeriodService::snapshotHash($live['lines']);
        $locked = $this->service()->lock(self::ACTOR, '2026-10', $source, $hash, 'October return', now: $this->after('2026-11'));
        $this->assertSame('locked', $locked['status']);
        $this->assertSame(2, $locked['lineCount']);
        $this->assertSame(self::ACTOR, $locked['period']['locked_by']);
        $this->assertSame('2026-10', $locked['period']['period']);
        $this->assertSame($hash, $locked['period']['totals']['snapshotSha256']);
        $this->assertSame(1, self::$db->table('audit_log')->where('entity_table', 'leela_gst_periods')->where('action', 'lock')->count());

        $readsBefore = $reads;
        $report = $this->service()->report('2026-10', $source);
        $this->assertSame($readsBefore, $reads, 'a locked period does not read the orders');
        $this->assertSame('snapshot', $report['source']);
        $this->assertTrue($report['integrity']['ok'], implode('; ', $report['integrity']['problems']));
        $this->assertSame($hash, GstPeriodService::snapshotHash($report['lines']));

        $again = $this->service()->lock(self::ACTOR, '2026-10', $source, now: $this->after('2026-11'));
        $this->assertSame('already_locked', $again['status']);
    }

    public function test_a_lock_freezes_only_the_report_the_user_reviewed(): void
    {
        $orders = [$this->order('2026-09-10T10:00:00Z', 105)];
        $hash = GstPeriodService::snapshotHash($this->service()->report('2026-09', $this->source($orders))['lines']);
        $orders[] = $this->order('2026-09-11T10:00:00Z', 50);
        $this->assertThrows(GstPeriodError::class, '/changed since this page was loaded/', fn () => $this->service()->lock(self::ACTOR, '2026-09', $this->source($orders), $hash, now: $this->after('2026-10')));
        $this->assertNull($this->service()->period('2026-09'));
    }

    public function test_unlock_is_for_gst_admins_and_archives_the_snapshot(): void
    {
        $orders = [$this->order('2026-08-10T10:00:00Z', 105), $this->order('2026-08-11T10:00:00Z', 210)];
        $locked = $this->service()->lock(self::ACTOR, '2026-08', $this->source($orders), now: $this->after('2026-09'));
        $this->assertThrows(GstPeriodError::class, '/Only a GST admin/', fn () => $this->service()->unlock(self::ACTOR, '2026-08', 'late credit note'));
        $this->assertThrows(GstPeriodError::class, '/Only a GST admin/', fn () => (new GstPeriodService(self::$db))->unlock(self::ADMIN, '2026-08', 'late credit note'));
        $this->assertThrows(GstPeriodError::class, '/Give a reason/', fn () => $this->service()->unlock(self::ADMIN, '2026-08', 'no'));
        $this->assertThrows(GstPeriodError::class, '/locked again/', fn () => $this->service()->unlock(self::ADMIN, '2026-08', 'late credit note', '2000-01-01 00:00:00'));

        $result = $this->service()->unlock(self::ADMIN, '2026-08', 'late credit note', $locked['period']['locked_at']);
        $this->assertSame('unlocked', $result['status']);
        $this->assertSame(2, $result['archivedLines']);
        $this->assertSame('open', $result['period']['status']);
        $this->assertSame(0, self::$db->table('leela_gst_invoice_lines')->where('period_id', $locked['period']['id'])->count());
        $archive = $this->service()->archivedSnapshots('2026-08');
        $this->assertCount(1, $archive);
        $this->assertSame('late credit note', $archive[0]['reason']);
        $this->assertCount(2, $archive[0]['lines']);
        $this->assertSame('already_open', $this->service()->unlock(self::ADMIN, '2026-08', 'late credit note')['status']);

        // It can be locked again from the current orders.
        $this->assertSame('locked', $this->service()->lock(self::ACTOR, '2026-08', $this->source($orders), now: $this->after('2026-09'))['status']);
    }

    public function test_compare_live_with_snapshot(): void
    {
        $orders = [$this->order('2026-07-10T10:00:00Z', 105)];
        $this->service()->lock(self::ACTOR, '2026-07', $this->source($orders), now: $this->after('2026-08'));
        $this->assertTrue($this->service()->compareLiveWithSnapshot('2026-07', $this->source($orders))['equal']);
        $orders[0]['lines'][0]['gross'] = 210;
        $orders[] = $this->order('2026-07-12T10:00:00Z', 50);
        $diff = $this->service()->compareLiveWithSnapshot('2026-07', $this->source($orders));
        $this->assertFalse($diff['equal']);
        $this->assertSame([$orders[0]['lines'][0]['id']], $diff['lines']['changed']);
        $this->assertSame([$orders[1]['lines'][0]['id']], $diff['lines']['added']);
        $this->assertContains('overall', $diff['totalDifferences']);
    }

    public function test_screen_state(): void
    {
        $state = $this->service()->screenState('2026-06', self::ADMIN, $this->after('2026-07'));
        $this->assertSame('open', $state['status']);
        $this->assertTrue($state['canLock']);
        $this->assertFalse($state['canUnlock']);
        $this->service()->lock(self::ACTOR, '2026-06', $this->source([]), now: $this->after('2026-07'));
        $state = $this->service()->screenState('2026-06', self::ADMIN, $this->after('2026-07'));
        $this->assertSame('locked', $state['status']);
        $this->assertSame(0, $state['lineCount']);
        $this->assertTrue($state['canUnlock']);
        $this->assertFalse($this->service()->screenState('2026-06', self::ACTOR)['canUnlock']);
    }

    public function test_the_database_guards_the_snapshot(): void
    {
        $orders = [$this->order('2026-05-10T10:00:00Z', 105)];
        $locked = $this->service()->lock(self::ACTOR, '2026-05', $this->source($orders), now: $this->after('2026-06'));
        $pid = $locked['period']['id'];
        $line = self::$db->table('leela_gst_invoice_lines')->where('period_id', $pid)->first();
        $this->assertStringContainsString('frozen snapshot', $this->failure(fn () => self::$db->statement("UPDATE leela_gst_invoice_lines SET gross = 1 WHERE id = '{$line->id}'")));
        $this->assertStringContainsString('cannot be deleted', $this->failure(fn () => self::$db->statement("DELETE FROM leela_gst_invoice_lines WHERE id = '{$line->id}'")));
        $copy = (array) $line;
        $copy['id'] = (string) Str::uuid();
        $copy['line_id'] = (string) Str::uuid();
        $copy['line_position'] = 9;
        $this->assertStringContainsString('not open', $this->failure(fn () => self::$db->table('leela_gst_invoice_lines')->insert($copy)));
        $this->assertStringContainsString('keeps its snapshot totals', $this->failure(fn () => self::$db->statement("UPDATE leela_gst_periods SET totals = JSON_OBJECT('lineCount', 0) WHERE id = '$pid'")));
        $this->assertStringContainsString('cannot be deleted', $this->failure(fn () => self::$db->statement("DELETE FROM leela_gst_periods WHERE id = '$pid'")));
        $this->assertStringContainsString('identity', $this->failure(fn () => self::$db->statement("UPDATE leela_gst_periods SET period = '2026-04' WHERE id = '$pid'")));

        // A period cannot be marked locked with totals its lines do not add up to.
        $open = (string) Str::uuid();
        self::$db->table('leela_gst_periods')->insert(['id' => $open, 'period' => '2026-03', 'status' => 'open', 'created_at' => '2026-04-01 00:00:00', 'updated_at' => '2026-04-01 00:00:00']);
        $this->assertStringContainsString('do not match', $this->failure(fn () => self::$db->statement(
            "UPDATE leela_gst_periods SET status = 'locked', locked_at = NOW(3), locked_by = 'x', totals = JSON_OBJECT('lineCount', 1, 'overall', JSON_OBJECT('gross', '1.00')) WHERE id = '$open'"
        )));
        $this->assertStringContainsString('starts open', $this->failure(fn () => self::$db->table('leela_gst_periods')->insert([
            'id' => (string) Str::uuid(), 'period' => '2026-02', 'status' => 'locked', 'locked_at' => '2026-03-01 00:00:00', 'locked_by' => 'x', 'totals' => '{}',
            'created_at' => '2026-03-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00',
        ])));
    }
}
