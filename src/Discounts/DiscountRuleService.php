<?php

namespace Leela\Ops\Discounts;

use Illuminate\Support\Str;
use Leela\Ops\Support\DecodesJsonColumns;
use Leela\Support\Audit;
use Leela\Support\Clock;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Discount rule policy. Port of leela-ops app/services/discounts.server.js (the policy part).
 *
 * A record carries `variant_ids`: the variants the rule is limited to (empty = every line). Targets are replaced as a
 * whole in the same transaction as the rule, and show in the audit row. The handle is given on create or made from
 * the name (-2, -3 ... until free) and never changes. `rule_updated_at` moves on every write: it is the tie-break of
 * the evaluation order. Deleting a rule that was ever applied deactivates it instead (its applications keep it).
 *
 * Dates: starts_at / ends_at accept a date or a date and time (UTC). An ends_at with no time means the end of that day.
 */
final class DiscountRuleService extends RecordService
{
    use DecodesJsonColumns;

    public const SCOPES = ['order', 'product'];

    public const ACTIONS = ['percentage_discount', 'fixed_discount', 'price_override', 'free_quantity'];

    private const TEXT = ['campaign' => ['Campaign', 200], 'customer_tag' => ['Customer Tag', 120], 'product_tag' => ['Product Tag', 120], 'notes' => ['Notes', 60000]];

    protected string $table = 'leela_discount_rules';

    protected string $noun = 'discount rule';

    protected array $searchColumns = ['name', 'handle', 'campaign', 'notes'];

    protected string $duplicateMessage = 'Another live discount rule already uses this handle.';

    protected array $checkMessages = [
        'leela_discount_rules_percentage_check' => 'A percentage discount cannot exceed 100.',
        'leela_discount_rules_window_check' => 'Ends At must be on or after Starts At.',
        'leela_discount_rules_action_value_check' => 'Action Value must be 0 or more.',
        'leela_discount_rules_min_qty_check' => 'Min Qty must be 0 or more.',
        'leela_discount_rules_min_amount_check' => 'Min Amount must be 0 or more.',
    ];

    protected array $jsonColumns = ['place_of_supply', 'pin_codes', 'allowed_roles'];

    protected array $boolColumns = ['active', 'stop_processing'];

    protected array $intColumns = ['version', 'priority', 'min_qty'];

    protected array $hiddenColumns = ['handle_key'];

    /** @var ?array<int, string> variant ids parsed for the write in progress (null = leave targets alone) */
    private ?array $targets = null;

    private ?string $givenHandle = null;

    public function create(string $actor, array $values, ?string $clientRequestId = null, ?string $requestId = null): array
    {
        $this->stage($values, false);
        try {
            return parent::create($actor, $values, $clientRequestId, $requestId);
        } finally {
            $this->targets = null;
            $this->givenHandle = null;
        }
    }

    public function update(string $actor, string $id, mixed $version, array $values, ?string $requestId = null): array
    {
        $this->stage($values, true);
        try {
            return parent::update($actor, $id, $version, $values, $requestId);
        } finally {
            $this->targets = null;
        }
    }

    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['active' => false], $requestId);
    }

    /** Soft delete; a rule that was ever applied is deactivated instead. */
    public function delete(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        $expected = $this->validVersion($version);
        try {
            return $this->db->transaction(function () use ($actor, $id, $expected, $requestId) {
                $before = $this->withTargets($this->lockLive($id));
                $applications = $this->db->table('leela_discount_rule_applications')->where('rule_id', $id)->count();
                if ($applications > 0) {
                    $this->casUpdate($id, $expected, ['active' => 0, 'rule_updated_at' => Clock::now()], $actor);
                    $after = $this->find($id);
                    Audit::write($this->db, $actor, $this->table, $id, 'deactivate', $before, $after, "$applications application(s): deactivated instead of deleted", $requestId);

                    return $after;
                }
                $this->casUpdate($id, $expected, ['deleted_at' => Clock::now()], $actor);
                $after = $this->find($id, includeDeleted: true);
                Audit::write($this->db, $actor, $this->table, $id, 'delete', $before, $after, null, $requestId);

                return $after;
            });
        } catch (\Throwable $error) {
            throw $this->mapError($error);
        }
    }

    public function find(string $id, bool $includeDeleted = false): ?array
    {
        $record = parent::find($id, $includeDeleted);

        return $record === null ? null : $this->withTargets($record);
    }

    /** Every live rule in the evaluation order, with its variant ids. */
    public function liveRules(): array
    {
        $rows = $this->db->table($this->table)->whereNull('deleted_at')->orderBy('priority')->orderByDesc('rule_updated_at')->orderBy('id')->get();
        $targets = $this->db->table('leela_discount_rule_targets')->orderBy('variant_id')->get()->groupBy('rule_id');
        $out = [];
        foreach ($rows as $row) {
            $record = $this->row($row);
            $record['variant_ids'] = ($targets->get($record['id']) ?? collect())->pluck('variant_id')->all();
            $out[] = $record;
        }

        return $out;
    }

    // ------------------------------------------------------------------ writes

    protected function insertRow(string $actor, array $data, ?string $clientRequestId, ?string $requestId, ?string $id = null): array
    {
        $id ??= (string) Str::uuid();
        $data = array_merge($data, $this->prepare($data, null, $actor, $requestId));
        $this->check($data);
        $now = Clock::now();
        $this->db->table($this->table)->insert(array_merge($data, [
            'id' => $id, 'client_request_id' => $clientRequestId,
            'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
        ]));
        $this->writeTargets($id, $this->targets ?? []);
        $record = $this->find($id);
        Audit::write($this->db, $actor, $this->table, $id, 'create', null, $record, null, $requestId);

        return $record;
    }

    protected function updateRow(string $actor, string $id, int $expected, array $data, ?string $requestId): array
    {
        $before = $this->withTargets($this->lockLive($id));
        $data = array_merge($data, $this->prepare($data, $before, $actor, $requestId));
        $this->check(array_merge($before, $data));
        $this->casUpdate($id, $expected, $data, $actor);
        if ($this->targets !== null) {
            $this->writeTargets($id, $this->targets);
        }
        $after = $this->find($id);
        Audit::write($this->db, $actor, $this->table, $id, 'update', $before, $after, null, $requestId);

        return $after;
    }

    protected function prepare(array $data, ?array $before, string $actor, ?string $requestId): array
    {
        $extra = ['rule_updated_at' => Clock::now()];
        if ($before === null) {
            $extra['handle'] = $this->givenHandle ?? $this->freeHandle((string) ($data['name'] ?? 'rule'));
        }

        return $extra;
    }

    protected function check(array $row): void
    {
        if (($row['action_type'] ?? null) === 'percentage_discount' && (float) $row['action_value'] > 100) {
            throw new ValidationError('A percentage discount cannot exceed 100.', 'action_value', 'out_of_range');
        }
        if (! empty($row['starts_at']) && ! empty($row['ends_at']) && $row['ends_at'] < $row['starts_at']) {
            throw new ValidationError('Ends At must be on or after Starts At.', 'ends_at', 'invalid_window');
        }
    }

    private function writeTargets(string $ruleId, array $variantIds): void
    {
        $this->db->table('leela_discount_rule_targets')->where('rule_id', $ruleId)->delete();
        if ($variantIds) {
            $this->db->table('leela_discount_rule_targets')->insert(array_map(fn ($v) => ['rule_id' => $ruleId, 'variant_id' => $v], $variantIds));
        }
    }

    private function withTargets(array $record): array
    {
        $record['variant_ids'] = $this->db->table('leela_discount_rule_targets')->where('rule_id', $record['id'])->orderBy('variant_id')->pluck('variant_id')->all();

        return $record;
    }

    private function freeHandle(string $name): string
    {
        $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(Str::ascii($name))), '-');
        $base = substr($base === '' ? 'rule' : $base, 0, 100);
        $handle = $base;
        for ($n = 2; $this->db->table($this->table)->where('handle_key', $handle)->exists(); $n++) {
            $handle = "$base-$n";
        }

        return $handle;
    }

    // ------------------------------------------------------------------ parsing

    /** Read the handle and the target list out of the submitted values, before the main parse. */
    private function stage(array $values, bool $partial): void
    {
        $this->targets = null;
        $this->givenHandle = null;
        if (array_key_exists('handle', $values)) {
            if ($partial) {
                throw new ValidationError('The handle of a rule cannot be changed.', 'handle', 'immutable');
            }
            $handle = Values::spaced($values['handle']);
            if ($handle !== null) {
                if (! preg_match('/^[a-z0-9][a-z0-9-]{0,118}$/', $handle)) {
                    throw new ValidationError('Handle must be lower-case letters, digits and hyphens.', 'handle', 'invalid_handle');
                }
                $this->givenHandle = $handle;
            }
        }
        if (array_key_exists('variant_ids', $values)) {
            $ids = [];
            foreach ($this->stringList($values['variant_ids'], 'Target variants', 'variant_ids') as $id) {
                $id = strtolower($id);
                if (! Values::isUuid($id) || ! $this->db->table('leela_product_variants')->where('id', $id)->whereNull('deleted_at')->exists()) {
                    throw new ValidationError("Target variant $id does not exist.", 'variant_ids', 'unknown_variant');
                }
                $ids[$id] = $id;
            }
            $this->targets = array_values($ids);
        } elseif (! $partial) {
            $this->targets = [];
        }
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($has('name') || ! $partial) {
            $name = Values::spaced($values['name'] ?? null);
            if ($name === null) {
                throw new ValidationError('Rule name is required.', 'name', 'missing_required_field');
            }
            $data['name'] = $this->limit($name, 200, 'Name', 'name');
        }
        if ($has('scope') || ! $partial) {
            $scope = Values::enumKey($values['scope'] ?? '');
            if (! in_array($scope, self::SCOPES, true)) {
                throw new ValidationError('Scope must be one of: '.implode(', ', self::SCOPES).'.', 'scope', 'unknown_scope');
            }
            $data['scope'] = $scope;
        }
        if ($has('action_type') || ! $partial) {
            $action = Values::enumKey($values['action_type'] ?? '');
            if (! in_array($action, self::ACTIONS, true)) {
                throw new ValidationError('Action Type must be one of: '.implode(', ', self::ACTIONS).'.', 'action_type', 'unknown_action');
            }
            $data['action_type'] = $action;
        }
        if ($has('action_value') || ! $partial) {
            $value = Values::decimal($values['action_value'] ?? null, 4, 12);
            if (! $value['ok'] || $value['value'] === null) {
                throw new ValidationError('Action Value is required and must be a number (0 or more).', 'action_value', 'invalid_number');
            }
            $data['action_value'] = $value['value'];
        }
        foreach (self::TEXT as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        if ($has('priority')) {
            $n = Values::integer($values['priority'], -1000000);
            if (! $n['ok']) {
                throw new ValidationError('Priority must be a whole number.', 'priority', 'invalid_number');
            }
            $data['priority'] = $n['value'] ?? 100;
        }
        if ($has('min_qty')) {
            $n = Values::integer($values['min_qty']);
            if (! $n['ok']) {
                throw new ValidationError('Min Qty must be a whole number (0 or more).', 'min_qty', 'invalid_number');
            }
            $data['min_qty'] = $n['value'];
        }
        if ($has('min_amount')) {
            $d = Values::decimal($values['min_amount'], 2, 12);
            if (! $d['ok']) {
                throw new ValidationError('Min Amount must be a number (0 or more).', 'min_amount', 'invalid_number');
            }
            $data['min_amount'] = $d['value'];
        }
        foreach (['active' => true, 'stop_processing' => false] as $column => $default) {
            if ($has($column)) {
                $flag = Values::blank($values[$column]) ? $default : Values::flag($values[$column]);
                if ($flag === null) {
                    throw new ValidationError(ucwords(str_replace('_', ' ', $column)).' must be yes or no.', $column, 'invalid_flag');
                }
                $data[$column] = $flag ? 1 : 0;
            }
        }
        foreach (['starts_at' => false, 'ends_at' => true] as $column => $endOfDay) {
            if ($has($column)) {
                $data[$column] = $this->moment($values[$column], $endOfDay, $column);
            }
        }
        if ($has('customer_type')) {
            $type = Values::blank($values['customer_type']) ? null : Values::enumKey($values['customer_type']);
            if ($type !== null && ! $this->db->table('leela_customer_types')->where('code', $type)->exists()) {
                throw new ValidationError("Unknown customer type \"{$values['customer_type']}\".", 'customer_type', 'unknown_type');
            }
            $data['customer_type'] = $type;
        }
        foreach (['place_of_supply' => 'Place of Supply', 'pin_codes' => 'PIN Codes', 'allowed_roles' => 'Allowed Roles'] as $column => $label) {
            if ($has($column)) {
                $data[$column] = $this->json($this->stringList($values[$column], $label, $column));
            }
        }

        return $data;
    }

    /** @return array<int, string> trimmed, de-duplicated (case-sensitive), blanks dropped; a list or a comma / newline text */
    private function stringList(mixed $value, string $label, string $field): array
    {
        if (is_array($value)) {
            $items = $value;
        } elseif (Values::blank($value)) {
            return [];
        } else {
            if (! is_scalar($value)) {
                throw new ValidationError("$label must be a list of text values.", $field, 'invalid_list');
            }
            $items = preg_split('/\s*[,\n]\s*/', trim((string) $value));
        }
        $out = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                throw new ValidationError("$label must be a list of text values.", $field, 'invalid_list');
            }
            $text = Values::spaced($item);
            if ($text !== null) {
                $out[$text] = $text;
            }
        }

        return array_values($out);
    }

    private function moment(mixed $value, bool $endOfDay, string $field): ?string
    {
        if (Values::blank($value)) {
            return null;
        }
        $text = trim((string) $value);
        $label = $field === 'starts_at' ? 'Starts At' : 'Ends At';
        $dateOnly = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $text);
        try {
            $at = new \DateTimeImmutable($text, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw new ValidationError("$label must be a date (YYYY-MM-DD) or a date and time.", $field, 'invalid_date');
        }
        if ($dateOnly && ! Values::date($text)['ok']) {
            throw new ValidationError("$label must be a real date.", $field, 'invalid_date');
        }
        if ($dateOnly && $endOfDay) {
            $at = $at->setTime(23, 59, 59, 999000);
        }

        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
