<?php

namespace Leela\Ops\Blessings;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\Clock;
use Leela\Support\ConcurrentEditError;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/** Print runs of blessing strips: import the codes of a run, then switch it on when the strips are packed. */
final class BlessingBatchService
{
    public const STATUSES = ['draft', 'active', 'retired'];

    public function __construct(private ConnectionInterface $db) {}

    /**
     * Import a print run as a draft batch, all or nothing.
     *
     * @param  iterable<array{guid: string, code: string, sheet: int|string, back_position: int|string}>  $rows
     */
    public function import(string $actor, string $name, iterable $rows, ?string $requestId = null): array
    {
        $name = Values::spaced($name) ?? throw new ValidationError('The print run needs a name.', 'name', 'missing_required_field');
        if (mb_strlen($name) > 120) {
            throw new ValidationError('The name must be at most 120 characters.', 'name', 'too_long');
        }
        $id = (string) Str::uuid();
        $strips = [];
        $line = 1;
        foreach ($rows as $row) {
            $line++;
            $code = BlessingService::normalise((string) ($row['code'] ?? ''));
            $guid = strtolower(trim((string) ($row['guid'] ?? '')));
            $sheet = filter_var($row['sheet'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $position = filter_var($row['back_position'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($code === null || ! Values::isUuid($guid) || $sheet === false || $position === false) {
                throw new ValidationError("Line $line is not a valid strip (guid, code, sheet and back_position are needed).", 'rows', 'invalid_row');
            }
            $strips[] = ['id' => $guid, 'code' => $code, 'batch_id' => $id, 'sheet' => $sheet, 'position' => $position];
        }
        if ($strips === []) {
            throw new ValidationError('The file has no strips.', 'rows', 'empty');
        }

        try {
            return $this->db->transaction(function () use ($actor, $name, $id, $strips, $requestId) {
                $now = Clock::now();
                $this->db->table('leela_blessing_batches')->insert([
                    'id' => $id, 'name' => $name, 'status' => 'draft', 'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
                ]);
                foreach (array_chunk($strips, 500) as $chunk) {
                    $this->db->table('leela_blessing_strips')->insert($chunk);
                }
                $batch = $this->get($id);
                Audit::write($this->db, $actor, 'leela_blessing_batches', $id, 'create', null, $batch, null, $requestId);

                return $batch;
            });
        } catch (QueryException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                throw new ConflictError('This print run was already imported, or a code in it is already used. Nothing was imported.', 'rows', 'duplicate', $error);
            }
            throw $error;
        }
    }

    public function setStatus(string $actor, string $id, mixed $version, string $status, ?string $requestId = null): array
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new ValidationError("Unknown status \"$status\" (draft, active or retired).", 'status', 'unknown_status');
        }

        return $this->db->transaction(function () use ($actor, $id, $version, $status, $requestId) {
            $this->db->table('leela_blessing_batches')->where('id', $id)->lockForUpdate()->first();
            $before = $this->get($id);
            if ((string) $version !== (string) $before['version']) {
                throw new ConcurrentEditError('This print run was changed by someone else. Reload and try again.', reason: 'stale_version');
            }
            if ($before['status'] === $status) {
                return $before;
            }
            $this->db->table('leela_blessing_batches')->where('id', $id)
                ->update(['status' => $status, 'updated_at' => Clock::now(), 'updated_by' => $actor, 'version' => $before['version'] + 1]);
            $after = $this->get($id);
            Audit::write($this->db, $actor, 'leela_blessing_batches', $id, 'status_change', $before, $after, null, $requestId);

            return $after;
        });
    }

    /** The batch, with how many strips it has and how many are claimed. */
    public function get(string $id): array
    {
        $batch = $this->db->table('leela_blessing_batches')->where('id', $id)->first() ?? throw new NotFoundError('This print run does not exist.');
        $strips = $this->db->table('leela_blessing_strips')->where('batch_id', $id)->selectRaw('COUNT(*) AS strips, COUNT(member_id) AS claimed')->first();

        return ['version' => (int) $batch->version, 'strips' => (int) $strips->strips, 'claimed' => (int) $strips->claimed] + (array) $batch;
    }

    public function idByName(string $name): string
    {
        return $this->db->table('leela_blessing_batches')->where('name', $name)->value('id') ?? throw new NotFoundError("There is no print run called \"$name\".");
    }
}
