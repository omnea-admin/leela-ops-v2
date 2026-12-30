<?php

namespace Leela\Ops\Tests\Blessings;

use Illuminate\Support\Str;
use Leela\Ops\Blessings\BlessingBatchService;
use Leela\Ops\Blessings\BlessingService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\ValidationError;

final class BlessingsTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private static int $next = 0;

    private function batches(): BlessingBatchService
    {
        return new BlessingBatchService(self::$db);
    }

    private function blessings(): BlessingService
    {
        return new BlessingService(self::$db);
    }

    /** @return list<array<string, mixed>> strips with codes that no other test uses */
    private function rows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $code = '';
            for ($n = ++self::$next, $d = 0; $d < 8; $d++, $n = intdiv($n, 24)) {
                $code = 'BCDFGHJKMNPQRTVWXY346789'[$n % 24].$code;
            }
            $rows[] = ['guid' => (string) Str::uuid(), 'code' => $code, 'sheet' => 1 + intdiv($i, 32), 'back_position' => 1 + $i % 32];
        }

        return $rows;
    }

    /** @return list<string> the codes of a new print run */
    private function printRun(int $count, string $status = 'active'): array
    {
        $rows = $this->rows($count);
        $batch = $this->batches()->import(self::ACTOR, 'Run '.Str::random(12), $rows);
        if ($status !== 'draft') {
            $this->batches()->setStatus(self::ACTOR, $batch['id'], $batch['version'], $status);
        }

        return array_column($rows, 'code');
    }

    private function member(?string $phone = null): string
    {
        $n = ++self::$next;

        return $this->blessings()->memberOf($this->blessings()->signIn("u$n", $phone ?? sprintf('+9190%08d', $n))['token']);
    }

    private function results(array $claim): array
    {
        return array_column($claim['results'], 'result', 'code');
    }

    public function test_a_strip_counts_once_for_the_first_member(): void
    {
        [$code, $other] = $this->printRun(2);
        [$first, $second] = [$this->member(), $this->member()];
        $this->assertSame(['results' => [['code' => $code, 'result' => 'added']], 'points' => 1], $this->blessings()->claim($first, [$code]));
        $this->assertSame(['results' => [['code' => $code, 'result' => 'yours']], 'points' => 1], $this->blessings()->claim($first, [$code]));
        $this->assertSame([$code => 'used', $other => 'added'], $this->results($this->blessings()->claim($second, [$code, $other])));
        $this->assertSame(1, $this->blessings()->points($second));
    }

    public function test_the_database_keeps_a_claimed_strip_with_its_owner(): void
    {
        [$code, $free] = $this->printRun(2);
        [$first, $second] = [$this->member(), $this->member()];
        $this->blessings()->claim($first, [$code]);
        $strip = fn (string $c) => self::$db->table('leela_blessing_strips')->where('code', $c);
        $this->assertStringContainsString('stays with its first owner', $this->failure(fn () => $strip($code)->update(['member_id' => $second])));
        $this->assertStringContainsString('stays with its first owner', $this->failure(fn () => $strip($code)->update(['member_id' => null, 'claimed_at' => null])));
        $this->assertStringContainsString('keeps its id, code', $this->failure(fn () => $strip($free)->update(['code' => 'YYYYYYYY'])));
        $this->assertStringContainsString('never deleted', $this->failure(fn () => $strip($free)->delete()));
    }

    public function test_codes_are_read_however_they_are_typed(): void
    {
        [$code] = $this->printRun(1);
        $typed = ' '.strtolower(substr($code, 0, 4)).'-'.substr($code, 4).' ';
        $claim = $this->blessings()->claim($this->member(), [$typed, $code]);
        $this->assertSame([['code' => $code, 'result' => 'added']], $claim['results'], 'the same code twice is one strip');
    }

    public function test_a_code_works_only_while_its_run_is_active(): void
    {
        $member = $this->member();
        [$draft] = $this->printRun(1, 'draft');
        [$retired] = $this->printRun(1, 'retired');
        $this->assertSame([$draft => 'unknown', $retired => 'unknown', 'hello' => 'unknown'], $this->results($this->blessings()->claim($member, [$draft, $retired, 'hello'])));
        $this->assertSame(0, $this->blessings()->points($member));
    }

    public function test_guessing_codes_is_stopped_until_the_next_day(): void
    {
        [$code] = $this->printRun(1);
        $member = $this->member();
        $this->blessings()->claim($member, array_map(fn ($i) => "wrong$i", range(1, BlessingService::MAX_WRONG_PER_DAY)));
        $this->assertThrows(ConflictError::class, '/tomorrow/', fn () => $this->blessings()->claim($member, [$code]));
        self::$db->table('leela_blessing_members')->where('id', $member)->update(['wrong_on' => '2026-01-01']);
        $this->assertSame([$code => 'added'], $this->results($this->blessings()->claim($member, [$code])));
    }

    public function test_the_number_of_codes_in_one_claim_is_limited(): void
    {
        $member = $this->member();
        $this->assertThrows(ValidationError::class, '/between 1 and 100/', fn () => $this->blessings()->claim($member, []));
        $this->assertThrows(ValidationError::class, '/between 1 and 100/', fn () => $this->blessings()->claim($member, array_fill(0, 101, 'x')));
        $this->assertThrows(ValidationError::class, '/short texts/', fn () => $this->blessings()->claim($member, [['x']]));
    }

    public function test_gifts_are_earned_at_10_25_50_and_100_once_each(): void
    {
        $codes = $this->printRun(101);
        $phone = '+919811122233';
        $member = $this->member($phone);
        $levels = fn () => array_column($this->blessings()->byPhone($phone)['gifts'], 'level');
        $take = function (int $n) use (&$codes, $member) {
            $this->blessings()->claim($member, array_splice($codes, 0, $n));
        };
        $take(9);
        $this->assertSame([], $levels());
        $take(1);
        $this->assertSame(['spark'], $levels());
        $take(15);
        $this->assertSame(['spark', 'glow'], $levels());
        $take(74);
        $this->assertSame(['spark', 'glow', 'flame'], $levels());
        $take(1);
        $take(1);
        $this->assertSame(['spark', 'glow', 'flame', 'radiance'], $levels());
        $this->assertSame(101, $this->blessings()->byPhone($phone)['points']);

        $this->blessings()->giveGift(self::ACTOR, $member, 'spark');
        $this->assertThrows(ConflictError::class, '/already given/', fn () => $this->blessings()->giveGift(self::ACTOR, $member, 'spark'));
        $this->assertThrows(NotFoundError::class, '/not reached/', fn () => $this->blessings()->giveGift(self::ACTOR, $this->member(), 'spark'));
    }

    public function test_one_person_on_two_phones_is_one_member(): void
    {
        $codes = $this->printRun(1);
        $a = $this->blessings()->signIn('same-user', '+919800000001');
        $this->blessings()->claim($this->blessings()->memberOf($a['token']), $codes);
        $b = $this->blessings()->signIn('same-user', '+919800000001');
        $this->assertSame(1, $b['points']);
        $this->assertSame($this->blessings()->memberOf($a['token']), $this->blessings()->memberOf($b['token']));
    }

    public function test_a_session_is_stored_hashed_and_ends(): void
    {
        $token = $this->blessings()->signIn('u-session', '+919800000002')['token'];
        $this->assertSame(0, self::$db->table('leela_blessing_sessions')->where('token_hash', $token)->count());
        self::$db->table('leela_blessing_sessions')->where('token_hash', hash('sha256', $token))->update(['expires_at' => '2026-01-01 00:00:00']);
        $this->assertNull($this->blessings()->memberOf($token));
        $this->assertNull($this->blessings()->memberOf(null));
        $this->assertNull($this->blessings()->memberOf('nonsense'));
    }

    public function test_an_import_is_all_or_nothing(): void
    {
        $rows = $this->rows(3);
        $this->batches()->import(self::ACTOR, 'January run', $rows);
        $count = self::$db->table('leela_blessing_strips')->count();
        $this->assertThrows(ConflictError::class, '/already imported/', fn () => $this->batches()->import(self::ACTOR, 'January run', $this->rows(1)));
        $this->assertThrows(ConflictError::class, '/Nothing was imported/', fn () => $this->batches()->import(self::ACTOR, 'Other run', [...$this->rows(2), ['guid' => (string) Str::uuid()] + $rows[0]]));
        $this->assertThrows(ValidationError::class, '/Line 3 /', fn () => $this->batches()->import(self::ACTOR, 'Bad run', [...$this->rows(1), ['code' => 'AEIOU123'] + $this->rows(1)[0]]));
        $this->assertThrows(ValidationError::class, '/no strips/', fn () => $this->batches()->import(self::ACTOR, 'Empty run', []));
        $this->assertSame($count, self::$db->table('leela_blessing_strips')->count());
        $this->assertSame(0, self::$db->table('leela_blessing_batches')->whereIn('name', ['Other run', 'Bad run', 'Empty run'])->count());
    }

    public function test_a_stale_change_of_a_run_is_refused(): void
    {
        $batch = $this->batches()->import(self::ACTOR, 'Stale run', $this->rows(1));
        $this->batches()->setStatus(self::ACTOR, $batch['id'], 1, 'active');
        $this->assertThrows(ConcurrentEditError::class, '/someone else/', fn () => $this->batches()->setStatus(self::ACTOR, $batch['id'], 1, 'retired'));
    }

    public function test_a_second_claim_waits_for_the_first_and_then_loses(): void
    {
        [$code] = $this->printRun(1);
        [$first, $second] = [$this->member(), $this->member()];
        $rival = new BlessingService(self::secondConnection());
        self::secondConnection()->statement('SET SESSION innodb_lock_wait_timeout = 1');
        self::$db->beginTransaction();
        $this->blessings()->claim($first, [$code]);
        $this->assertStringContainsString('Lock wait timeout', $this->failure(fn () => $rival->claim($second, [$code])));
        self::$db->commit();
        $this->assertSame([$code => 'used'], $this->results($rival->claim($second, [$code])));
        $this->assertSame([1, 0], [$this->blessings()->points($first), $this->blessings()->points($second)]);
    }
}
