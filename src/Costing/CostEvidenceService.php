<?php

namespace Leela\Ops\Costing;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\Clock;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Cost evidence for raw articles: quotes and estimates, and inbound trips with their receipt lines.
 * Ported from the append-only part of leela-ops pricing costing phase 1.
 *
 * Costs are facts. A row is never edited or deleted: a wrong row is voided once (with who and why) and a new
 * row is entered. The database enforces this with triggers. Voiding a trip voids all of its receipt lines,
 * because lines have no void fields of their own. Every write also writes its audit_log row.
 */
final class CostEvidenceService
{
    public const SOURCES = ['quote', 'estimate'];

    public function __construct(private ConnectionInterface $db) {}

    /** @return array The new estimate row. */
    public function addEstimate(string $actor, array $values, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $article = $this->rawArticle($values['article_id'] ?? null);
        $cost = Values::decimal($values['cost_per_kg'] ?? null, 4, 14);
        if (! $cost['ok'] || $cost['value'] === null) {
            throw new ValidationError('Cost per kg is required and must be a number (0 or more).', 'cost_per_kg', 'invalid_number');
        }
        $validFrom = Values::date($values['valid_from'] ?? null);
        if (! $validFrom['ok'] || $validFrom['value'] === null) {
            throw new ValidationError('Valid From is required (YYYY-MM-DD).', 'valid_from', 'invalid_date');
        }
        $source = Values::enumKey($values['source'] ?? '');
        if (! in_array($source, self::SOURCES, true)) {
            throw new ValidationError('Source must be quote or estimate.', 'source', 'unknown_source');
        }
        $id = (string) Str::uuid();
        $this->guard(fn () => $this->db->transaction(function () use ($actor, $values, $article, $cost, $validFrom, $source, $id, $requestId) {
            $this->db->table('leela_article_cost_estimates')->insert([
                'id' => $id, 'article_id' => $article->id, 'cost_per_kg' => $cost['value'], 'valid_from' => $validFrom['value'], 'source' => $source,
                'supplier_id' => $this->optionalUuid($values['supplier_id'] ?? null, 'Supplier', 'supplier_id'),
                'supplier_name' => $this->text($values['supplier_name'] ?? null, 200, 'Supplier Name', 'supplier_name'),
                'reference' => $this->text($values['reference'] ?? null, 200, 'Reference', 'reference'),
                'note' => $this->text($values['note'] ?? null, 60000, 'Note', 'note'),
                'entered_by' => $actor, 'entered_at' => Clock::now(),
            ]);
            Audit::write($this->db, $actor, 'leela_article_cost_estimates', $id, 'create', null, $this->estimate($id), null, $requestId);
        }));

        return $this->estimate($id);
    }

    public function voidEstimate(string $actor, string $id, string $reason, ?string $requestId = null): array
    {
        return $this->voidRow($actor, 'leela_article_cost_estimates', $id, $reason, $requestId, fn () => $this->estimate($id));
    }

    public function estimate(string $id): ?array
    {
        return $this->one('leela_article_cost_estimates', $id);
    }

    /** Estimates of one article, newest validity first. Voided ones only when asked for. */
    public function estimates(string $articleId, bool $includeVoided = false): array
    {
        $query = $this->db->table('leela_article_cost_estimates')->where('article_id', $articleId);
        if (! $includeVoided) {
            $query->whereNull('voided_at');
        }

        return $query->orderByDesc('valid_from')->orderByDesc('entered_at')->get()->map(fn ($r) => (array) $r)->all();
    }

    /**
     * Record an inbound trip and its receipt lines together.
     *
     * @param  array<int, array<string, mixed>>  $lines  article_id, qty_kg, price_per_kg, supplier_id?, supplier_name?, invoice_no?, invoice_date?, note?
     * @return array The trip with its lines under "lines".
     */
    public function recordTrip(string $actor, array $trip, array $lines, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        if ($lines === []) {
            throw new ValidationError('A trip needs at least one receipt line.', 'lines', 'missing_required_field');
        }
        $date = Values::date($trip['trip_date'] ?? null);
        if (! $date['ok'] || $date['value'] === null) {
            throw new ValidationError('Trip Date is required (YYYY-MM-DD).', 'trip_date', 'invalid_date');
        }
        $cost = Values::decimal($trip['trip_cost'] ?? '0', 2, 14);
        if (! $cost['ok'] || $cost['value'] === null) {
            throw new ValidationError('Trip Cost must be a number (0 or more).', 'trip_cost', 'invalid_number');
        }
        $prepared = [];
        foreach (array_values($lines) as $index => $line) {
            $qty = Values::decimal($line['qty_kg'] ?? null, 3, 14);
            if (! $qty['ok'] || $qty['value'] === null || (float) $qty['value'] <= 0) {
                throw new ValidationError('Line '.($index + 1).': Quantity (kg) must be above 0.', 'qty_kg', 'invalid_number');
            }
            $price = Values::decimal($line['price_per_kg'] ?? null, 4, 14);
            if (! $price['ok'] || $price['value'] === null) {
                throw new ValidationError('Line '.($index + 1).': Price per kg is required (0 or more).', 'price_per_kg', 'invalid_number');
            }
            $invoiceDate = Values::date($line['invoice_date'] ?? null);
            if (! $invoiceDate['ok']) {
                throw new ValidationError('Line '.($index + 1).': Invoice Date must be a date (YYYY-MM-DD).', 'invoice_date', 'invalid_date');
            }
            $prepared[] = [
                'line_no' => $index + 1, 'article_id' => $line['article_id'] ?? null, 'qty_kg' => $qty['value'], 'price_per_kg' => $price['value'],
                'supplier_id' => $this->optionalUuid($line['supplier_id'] ?? null, 'Supplier', 'supplier_id'),
                'supplier_name' => $this->text($line['supplier_name'] ?? null, 200, 'Supplier Name', 'supplier_name'),
                'invoice_no' => $this->text($line['invoice_no'] ?? null, 64, 'Invoice No', 'invoice_no'),
                'invoice_date' => $invoiceDate['value'], 'note' => $this->text($line['note'] ?? null, 60000, 'Note', 'note'),
            ];
        }
        $row = [
            'trip_date' => $date['value'], 'trip_cost' => $cost['value'],
            'transporter_name' => $this->text($trip['transporter_name'] ?? null, 200, 'Transporter', 'transporter_name'),
            'vehicle_ref' => $this->text($trip['vehicle_ref'] ?? null, 64, 'Vehicle', 'vehicle_ref'),
            'note' => $this->text($trip['note'] ?? null, 60000, 'Note', 'note'),
        ];
        $id = (string) Str::uuid();
        $this->guard(fn () => $this->db->transaction(function () use ($actor, $row, $prepared, $id, $requestId) {
            foreach ($prepared as $i => $line) {
                $this->rawArticle($line['article_id']);
                $prepared[$i]['id'] = (string) Str::uuid();
                $prepared[$i]['trip_id'] = $id;
            }
            $this->db->table('leela_inbound_trips')->insert(array_merge($row, ['id' => $id, 'entered_by' => $actor, 'entered_at' => Clock::now()]));
            $this->db->table('leela_article_receipts')->insert($prepared);
            Audit::write($this->db, $actor, 'leela_inbound_trips', $id, 'create', null, $this->trip($id), null, $requestId);
        }));

        return $this->trip($id);
    }

    public function voidTrip(string $actor, string $id, string $reason, ?string $requestId = null): array
    {
        return $this->voidRow($actor, 'leela_inbound_trips', $id, $reason, $requestId, fn () => $this->trip($id));
    }

    /** The trip with its receipt lines (in line order) under "lines". */
    public function trip(string $id): ?array
    {
        $trip = $this->one('leela_inbound_trips', $id);
        if (! $trip) {
            return null;
        }
        $trip['lines'] = $this->db->table('leela_article_receipts')->where('trip_id', $id)->orderBy('line_no')->get()->map(fn ($r) => (array) $r)->all();

        return $trip;
    }

    /** Receipt lines of one article from trips that are not voided, newest trip first. */
    public function receipts(string $articleId): array
    {
        return $this->db->table('leela_article_receipts as r')->join('leela_inbound_trips as t', 't.id', '=', 'r.trip_id')
            ->where('r.article_id', $articleId)->whereNull('t.voided_at')
            ->orderByDesc('t.trip_date')->orderByDesc('t.entered_at')->orderBy('r.line_no')
            ->get(['r.*', 't.trip_date', 't.trip_cost'])->map(fn ($r) => (array) $r)->all();
    }

    // ------------------------------------------------------------------ internals

    private function voidRow(string $actor, string $table, string $id, string $reason, ?string $requestId, callable $load): array
    {
        $this->requireActor($actor);
        if (trim($reason) === '') {
            throw new ValidationError('A reason is required to void a record.', 'void_reason', 'missing_required_field');
        }
        if (mb_strlen(trim($reason)) > 500) {
            throw new ValidationError('The reason must be at most 500 characters.', 'void_reason', 'too_long');
        }
        $this->guard(fn () => $this->db->transaction(function () use ($actor, $table, $id, $reason, $requestId, $load) {
            $before = $this->one($table, $id, lock: true);
            if (! $before) {
                throw new NotFoundError('This record no longer exists.');
            }
            if ($before['voided_at'] !== null) {
                throw new ConflictError('This record is already voided.', reason: 'already_voided');
            }
            $this->db->table($table)->where('id', $id)->update(['voided_at' => Clock::now(), 'voided_by' => $actor, 'void_reason' => trim($reason)]);
            Audit::write($this->db, $actor, $table, $id, 'void', $before, $load(), trim($reason), $requestId);
        }));

        return $load();
    }

    private function one(string $table, string $id, bool $lock = false): ?array
    {
        if (! Values::isUuid($id)) {
            return null;
        }
        $query = $this->db->table($table)->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();

        return $row ? (array) $row : null;
    }

    private function rawArticle(mixed $id): object
    {
        $article = Values::isUuid($id) ? $this->db->table('leela_articles')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if (! $article) {
            throw new ValidationError('The article does not exist.', 'article_id', 'unknown_article');
        }
        if ($article->kind !== 'raw') {
            throw new ValidationError("\"{$article->name}\" is not a raw item, so it has no cost per kg.", 'article_id', 'wrong_kind');
        }

        return $article;
    }

    private function optionalUuid(mixed $value, string $label, string $field): ?string
    {
        $text = Values::text($value);
        if ($text !== null && ! Values::isUuid($text)) {
            throw new ValidationError("$label is not a valid id.", $field, 'invalid_id');
        }

        return $text;
    }

    private function text(mixed $value, int $max, string $label, string $field): ?string
    {
        $text = Values::text($value);
        if ($text !== null && mb_strlen($text) > $max) {
            throw new ValidationError("$label must be at most $max characters.", $field, 'too_long');
        }

        return $text;
    }

    private function requireActor(string $actor): void
    {
        if (trim($actor) === '') {
            throw new \InvalidArgumentException('actor is required.');
        }
    }

    /** Translate database refusals (foreign keys, checks, the append-only triggers) into service errors. */
    private function guard(callable $work): void
    {
        try {
            $work();
        } catch (QueryException $error) {
            $code = (int) ($error->errorInfo[1] ?? 0);
            $message = (string) ($error->errorInfo[2] ?? $error->getMessage());
            if (in_array($code, [1451, 1452], true)) {
                throw new ValidationError('A record this entry refers to does not exist.', reason: 'foreign_key', previous: $error);
            }
            if (in_array($code, [1264, 1406, 1690], true)) {
                throw new ValidationError('A value is too large or too long.', reason: 'out_of_range', previous: $error);
            }
            if ($code === 3819 || $code === 1644) {
                throw new ValidationError("Invalid entry: $message.", reason: 'check_violation', previous: $error);
            }
            throw $error;
        }
    }
}
