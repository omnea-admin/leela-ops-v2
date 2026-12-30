<?php

namespace Leela\Ops\Blessings;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\Clock;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\ValidationError;

/**
 * Members, claims and gifts of the blessings scheme.
 *
 * Rules (the database enforces the first two as well):
 *  - a strip counts once, for the first verified member who claims it, and never moves;
 *  - a gift is earned once per member and level;
 *  - only a member whose mobile number omnea-api verified can claim;
 *  - a member who tries too many unknown codes in a day is stopped until the next day (guessing).
 */
final class BlessingService
{
    public const MAX_CODES = 100;

    public const MAX_WRONG_PER_DAY = 20;

    public const SESSION_DAYS = 180;

    private const ATTEMPTS = 3;

    private const LOCAL_ZONE = 'Asia/Kolkata';

    public function __construct(private ConnectionInterface $db) {}

    /** The 8 printed characters, however they were typed; null when it cannot be a code. */
    public static function normalise(string $code): ?string
    {
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code));

        return preg_match('/^[BCDFGHJKMNPQRTVWXY346789]{8}$/D', $code) ? $code : null;
    }

    /**
     * Start a session for a person omnea-api has verified. The token is returned once and stored only as a hash.
     *
     * @return array{token: string, points: int}
     */
    public function signIn(string $userId, string $phone): array
    {
        $token = Str::random(64);

        return $this->db->transaction(function () use ($userId, $phone, $token) {
            $now = Clock::now();
            // One statement, so two first sign-ins at the same moment cannot make two members.
            $this->db->table('leela_blessing_members')->upsert(
                [['id' => (string) Str::uuid(), 'user_id' => $userId, 'phone' => $phone, 'created_at' => $now, 'updated_at' => $now]],
                ['user_id'], ['phone', 'updated_at'],
            );
            $member = $this->db->table('leela_blessing_members')->where('user_id', $userId)->lockForUpdate()->value('id');
            $this->db->table('leela_blessing_sessions')->where('member_id', $member)->where('expires_at', '<=', $now)->delete();
            $this->db->table('leela_blessing_sessions')->insert([
                'token_hash' => hash('sha256', $token), 'member_id' => $member, 'created_at' => $now,
                'expires_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+'.self::SESSION_DAYS.' days')->format('Y-m-d H:i:s.v'),
            ]);

            return ['token' => $token, 'points' => $this->points($member)];
        }, self::ATTEMPTS);
    }

    /** The member id of a live session, or null. */
    public function memberOf(?string $token): ?string
    {
        if ($token === null || $token === '') {
            return null;
        }

        return $this->db->table('leela_blessing_sessions')->where('token_hash', hash('sha256', $token))->where('expires_at', '>', Clock::now())->value('member_id');
    }

    public function points(string $memberId): int
    {
        return $this->db->table('leela_blessing_strips')->where('member_id', $memberId)->count();
    }

    /**
     * Claim codes for a member. Results are in the order given, one per distinct code:
     * added (counts now), yours (you already had it), used (someone else was first), unknown.
     *
     * @param  array<int, mixed>  $codes
     * @return array{results: list<array{code: string, result: string}>, points: int}
     */
    public function claim(string $memberId, array $codes, ?string $requestId = null): array
    {
        if ($codes === [] || count($codes) > self::MAX_CODES) {
            throw new ValidationError('Send between 1 and '.self::MAX_CODES.' codes.', 'codes', 'too_many_codes');
        }
        $asked = [];
        foreach ($codes as $raw) {
            if (! is_string($raw) || strlen($raw) > 40) {
                throw new ValidationError('Codes must be short texts.', 'codes', 'invalid_codes');
            }
            $code = self::normalise($raw);
            $asked[$code ?? trim($raw)] ??= $code;
        }

        return $this->db->transaction(function () use ($memberId, $asked, $requestId) {
            // The member row is locked first: two phones of one member take turns.
            $member = $this->db->table('leela_blessing_members')->where('id', $memberId)->lockForUpdate()->first() ?? throw new NotFoundError('This member does not exist.');
            $today = (new \DateTimeImmutable('now', new \DateTimeZone(self::LOCAL_ZONE)))->format('Y-m-d');
            $wrong = $member->wrong_on === $today ? (int) $member->wrong_codes : 0;
            if ($wrong >= self::MAX_WRONG_PER_DAY) {
                throw new ConflictError('Too many codes that we do not know. Please try again tomorrow.', 'codes', 'too_many');
            }

            // Locking reads, always in code order: the first member to get here owns the strip, the next one sees it.
            $strips = $this->db->table('leela_blessing_strips')->whereIn('code', array_values(array_filter($asked)))->orderBy('code')->lockForUpdate()->get()->keyBy('code');
            $active = $this->db->table('leela_blessing_batches')->whereIn('id', $strips->pluck('batch_id')->unique()->all())->where('status', 'active')->pluck('id')->flip();

            $results = [];
            $added = [];
            $unknown = 0;
            foreach ($asked as $shown => $code) {
                $strip = $code === null ? null : $strips->get($code);
                $result = match (true) {
                    $strip === null => 'unknown',
                    $strip->member_id === $memberId => 'yours',
                    $strip->member_id !== null => 'used',
                    ! $active->has($strip->batch_id) => 'unknown',
                    default => 'added',
                };
                $results[] = ['code' => (string) $shown, 'result' => $result];
                $result === 'added' && $added[] = $strip->id;
                $result === 'unknown' && $unknown++;
            }

            $now = Clock::now();
            if ($added !== []) {
                $this->db->table('leela_blessing_strips')->whereIn('id', $added)->whereNull('member_id')->update(['member_id' => $memberId, 'claimed_at' => $now]);
            }
            if ($unknown > 0) {
                $this->db->table('leela_blessing_members')->where('id', $memberId)->update(['wrong_codes' => $wrong + $unknown, 'wrong_on' => $today, 'updated_at' => $now]);
            }
            $points = $this->points($memberId);
            if ($added !== []) {
                $this->db->table('leela_blessing_gifts')->insertOrIgnore(array_map(
                    fn (string $level) => ['id' => (string) Str::uuid(), 'member_id' => $memberId, 'level' => $level, 'reached_at' => $now],
                    Levels::reached($points),
                ));
                Audit::write($this->db, "member:$memberId", 'leela_blessing_members', $memberId, 'claim', ['points' => $points - count($added)], ['points' => $points, 'strips' => $added], null, $requestId);
            }

            return ['results' => $results, 'points' => $points];
        }, self::ATTEMPTS);
    }

    /** What staff see when someone writes to say they have reached a level. */
    public function byPhone(string $phone): array
    {
        $member = $this->db->table('leela_blessing_members')->where('phone', $phone)->orderByDesc('updated_at')->first() ?? throw new NotFoundError('Nobody has joined with this number yet.');
        $gifts = $this->db->table('leela_blessing_gifts')->where('member_id', $member->id)->orderBy('level')->get(['level', 'reached_at', 'given_at', 'given_by'])->map(fn ($g) => (array) $g)->all();

        return ['id' => $member->id, 'phone' => $member->phone, 'points' => $this->points($member->id), 'gifts' => $gifts];
    }

    /** Record that a gift was handed over. A gift is given once. */
    public function giveGift(string $actor, string $memberId, string $level, ?string $requestId = null): void
    {
        $this->db->transaction(function () use ($actor, $memberId, $level, $requestId) {
            $gift = $this->db->table('leela_blessing_gifts')->where('member_id', $memberId)->where('level', $level)->lockForUpdate()->first()
                ?? throw new NotFoundError('This member has not reached that level.');
            if ($gift->given_at !== null) {
                throw new ConflictError('This gift was already given.', 'level', 'already_given');
            }
            $given = ['given_at' => Clock::now(), 'given_by' => $actor];
            $this->db->table('leela_blessing_gifts')->where('id', $gift->id)->update($given);
            Audit::write($this->db, $actor, 'leela_blessing_gifts', $gift->id, 'given', (array) $gift, $given + (array) $gift, null, $requestId);
        });
    }
}
