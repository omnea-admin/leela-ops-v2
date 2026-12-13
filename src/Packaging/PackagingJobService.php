<?php

namespace Leela\Ops\Packaging;

use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Packaging jobs: one run of packing a batch against a packaging spec.
 * Ported from leela-ops app/services/packaging/jobs.server.js. Job references are unique among live jobs,
 * ignoring case. Quantities are whole numbers, the end time cannot be before the start time.
 */
final class PackagingJobService extends RecordService
{
    public const STATUSES = ['planned', 'ready', 'in_progress', 'on_hold', 'completed', 'cancelled'];

    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    protected string $table = 'leela_packaging_jobs';

    protected string $noun = 'packaging job';

    protected array $searchColumns = ['job_ref', 'batch_ref', 'assigned_to_text', 'location', 'notes'];

    protected string $duplicateMessage = 'Another packaging job already uses this Job Reference.';

    protected array $checkMessages = [
        'leela_packaging_jobs_time_ck' => 'End time cannot be before the start time.',
        'leela_packaging_jobs_actual_cost_check' => 'Actual Packaging Cost must be 0 or more.',
    ];

    protected array $intColumns = ['version', 'planned_qty', 'completed_qty', 'rejected_qty'];

    protected array $hiddenColumns = ['ref_key'];

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($has('job_ref') || ! $partial) {
            $ref = Values::spaced($values['job_ref'] ?? null);
            if ($ref === null) {
                throw new ValidationError('Job Reference is required.', 'job_ref', 'missing_required_field');
            }
            $data['job_ref'] = $this->limit($ref, 64, 'Job Reference', 'job_ref');
        }
        foreach (['batch_ref' => ['Batch Reference', 64], 'assigned_user_id' => ['Assigned User', 191], 'assigned_to_text' => ['Assigned To', 200], 'location' => ['Location', 200], 'notes' => ['Notes', 60000]] as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        foreach (['spec_id' => 'Packaging Spec', 'product_id' => 'Product', 'variant_id' => 'Variant'] as $column => $label) {
            if ($has($column)) {
                $id = Values::text($values[$column]);
                if ($id !== null && ! Values::isUuid($id)) {
                    throw new ValidationError("$label is not a valid id.", $column, 'invalid_id');
                }
                $data[$column] = $id;
            }
        }
        if ($has('job_date')) {
            $date = Values::date($values['job_date']);
            if (! $date['ok']) {
                throw new ValidationError('Job Date must be a date (YYYY-MM-DD).', 'job_date', 'invalid_date');
            }
            $data['job_date'] = $date['value'];
        }
        foreach (['planned_qty' => 'Planned Qty', 'completed_qty' => 'Completed Qty', 'rejected_qty' => 'Rejected Qty'] as $column => $label) {
            if ($has($column)) {
                $n = Values::integer($values[$column]);
                if (! $n['ok']) {
                    throw new ValidationError("$label must be a whole number (0 or more).", $column, 'invalid_number');
                }
                $data[$column] = $n['value'];
            }
        }
        foreach (['start_at' => 'Start', 'end_at' => 'End'] as $column => $label) {
            if ($has($column)) {
                $data[$column] = $this->dateTime($values[$column], $label, $column);
            }
        }
        if ($has('actual_packaging_cost')) {
            $cost = Values::decimal($values['actual_packaging_cost'], 4, 12);
            if (! $cost['ok']) {
                throw new ValidationError('Actual Packaging Cost must be a number (0 or more).', 'actual_packaging_cost', 'invalid_number');
            }
            $data['actual_packaging_cost'] = $cost['value'];
        }
        if ($has('variance_cost')) {
            $data['variance_cost'] = $this->signedDecimal($values['variance_cost'], 'Variance Cost', 'variance_cost');
        }
        foreach (['priority' => [self::PRIORITIES, 'normal', 'priority'], 'status' => [self::STATUSES, 'planned', 'status']] as $column => [$allowed, $default, $label]) {
            if ($has($column)) {
                $value = Values::blank($values[$column]) ? $default : Values::enumKey($values[$column]);
                if (! in_array($value, $allowed, true)) {
                    throw new ValidationError("Unknown $label \"{$values[$column]}\" (".implode(', ', $allowed).').', $column, "unknown_$label");
                }
                $data[$column] = $value;
            }
        }

        return $data;
    }

    /** A UTC "Y-m-d H:i:s.v" string from an ISO or "Y-m-d H:i[:s]" input (no zone = UTC), or null. */
    private function dateTime(mixed $value, string $label, string $column): ?string
    {
        if (Values::blank($value)) {
            return null;
        }
        try {
            $moment = new \DateTimeImmutable(trim((string) $value), new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw new ValidationError("$label must be a date and time.", $column, 'invalid_date');
        }

        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private function signedDecimal(mixed $value, string $label, string $column): ?string
    {
        if (Values::blank($value)) {
            return null;
        }
        $cleaned = preg_replace('/[,\s]/u', '', trim((string) $value));
        if (! preg_match('/^-?\d+(\.\d+)?$/', $cleaned) || abs((float) $cleaned) >= 1e8) {
            throw new ValidationError("$label is not a valid number.", $column, 'invalid_number');
        }

        return number_format(round((float) $cleaned, 4), 4, '.', '');
    }

    protected function check(array $row): void
    {
        if (! empty($row['start_at']) && ! empty($row['end_at']) && $row['end_at'] < $row['start_at']) {
            throw new ValidationError('End time cannot be before the start time.', 'end_at', 'time_order');
        }
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        if (! empty($row['job_ref']) && $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id)->where('ref_key', mb_strtolower($row['job_ref']))->exists()) {
            throw new ConflictError("Job Reference \"{$row['job_ref']}\" is already used by another packaging job.", 'job_ref', 'duplicate');
        }
    }

    protected function statusesMatching(string $needle): array
    {
        return array_values(array_filter(self::STATUSES, fn ($s) => str_contains($s, mb_strtolower($needle))));
    }
}
