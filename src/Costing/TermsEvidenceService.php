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
 * Price and terms evidence: cost component prices, channel terms (margin, deductions, credit days, listing fee by
 * customer type, account and variant) and outbound freight rates per carton. Ported from the append-only part of the
 * old costing phase 1, like CostEvidenceService.
 *
 * A row is never edited or deleted: a wrong row is voided once (who and why) and a new row is entered, and the
 * database enforces that with triggers. A row is valid from its valid_from until the next valid_from of the same
 * scope, so no end date is stored. Every write also writes its audit_log row.
 */
final class TermsEvidenceService
{
    public const PRICE_SOURCES = ['invoice', 'quote', 'estimate', 'rate'];

    public const MARGIN_BASES = ['pct_off_mrp', 'fixed_rs_off_mrp'];

    private const PRICES = 'leela_cost_component_prices';

    private const TERMS = 'leela_channel_terms';

    private const FREIGHT = 'leela_outbound_freight_rates';

    public function __construct(private ConnectionInterface $db) {}

    // ------------------------------------------------------------------ component prices

    public function addComponentPrice(string $actor, array $values, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $component = Values::isUuid($values['component_id'] ?? null)
            ? $this->db->table('leela_cost_components')->where('id', $values['component_id'])->whereNull('deleted_at')->first() : null;
        if (! $component) {
            throw new ValidationError('The cost component does not exist.', 'component_id', 'unknown_component');
        }
        $cost = Values::decimal($values['unit_cost'] ?? null, 4, 14);
        if (! $cost['ok'] || $cost['value'] === null) {
            throw new ValidationError('Unit cost is required and must be a number (0 or more).', 'unit_cost', 'invalid_number');
        }
        $source = Values::enumKey($values['source'] ?? '');
        if (! in_array($source, self::PRICE_SOURCES, true)) {
            throw new ValidationError('Source must be one of: '.implode(', ', self::PRICE_SOURCES).'.', 'source', 'unknown_source');
        }
        $row = [
            'component_id' => $component->id, 'unit_cost' => $cost['value'], 'valid_from' => $this->requiredDate($values['valid_from'] ?? null),
            'source' => $source, 'supplier_id' => $this->supplier($values['supplier_id'] ?? null),
            'supplier_name' => $this->text($values['supplier_name'] ?? null, 200, 'Supplier Name', 'supplier_name'),
            'reference' => $this->text($values['reference'] ?? null, 200, 'Reference', 'reference'),
            'note' => $this->text($values['note'] ?? null, 60000, 'Note', 'note'),
        ];

        return $this->insert(self::PRICES, $actor, $row, $requestId);
    }

    public function voidComponentPrice(string $actor, string $id, string $reason, ?string $requestId = null): array
    {
        return $this->voidRow($actor, self::PRICES, $id, $reason, $requestId);
    }

    public function componentPrice(string $id): ?array
    {
        return $this->one(self::PRICES, $id);
    }

    /** Prices of one component, newest validity first. Voided ones only when asked for. */
    public function componentPrices(string $componentId, bool $includeVoided = false): array
    {
        return $this->list(self::PRICES, ['component_id' => $componentId], $includeVoided);
    }

    // ------------------------------------------------------------------ channel terms

    /**
     * @param  array  $values  customer_type, account_id?, account_name?, variant_id?, margin_basis?, margin_value?,
     *                         extra_deduction_pct?, credit_days?, listing_fee_per_unit?, valid_from, note?
     */
    public function addChannelTerm(string $actor, array $values, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $type = $this->customerType($values['customer_type'] ?? null, true);
        [$accountId, $accountName] = $this->account($values['account_id'] ?? null, $values['account_name'] ?? null);
        $variant = Values::text($values['variant_id'] ?? null);
        if ($variant !== null && (! Values::isUuid($variant) || ! $this->db->table('leela_product_variants')->where('id', $variant)->whereNull('deleted_at')->exists())) {
            throw new ValidationError('The variant does not exist.', 'variant_id', 'unknown_variant');
        }
        $basis = Values::blank($values['margin_basis'] ?? null) ? null : Values::enumKey($values['margin_basis']);
        if ($basis !== null && ! in_array($basis, self::MARGIN_BASES, true)) {
            throw new ValidationError('Margin Basis must be pct_off_mrp or fixed_rs_off_mrp.', 'margin_basis', 'unknown_basis');
        }
        $marginValue = $this->optionalDecimal($values['margin_value'] ?? null, 4, 12, 'Margin Value', 'margin_value');
        if (($basis === null) !== ($marginValue === null)) {
            throw new ValidationError('Margin Basis and Margin Value must be given together.', 'margin_value', 'margin_pair');
        }
        if ($basis === 'pct_off_mrp' && (float) $marginValue >= 95) {
            throw new ValidationError('A percent margin off MRP must be below 95.', 'margin_value', 'out_of_range');
        }
        $extra = $this->optionalDecimal($values['extra_deduction_pct'] ?? null, 3, 6, 'Extra Deduction', 'extra_deduction_pct', 59.999);
        $credit = null;
        if (! Values::blank($values['credit_days'] ?? null)) {
            $n = Values::integer($values['credit_days'], 0);
            if (! $n['ok'] || $n['value'] === null || $n['value'] > 365) {
                throw new ValidationError('Credit Days must be a whole number from 0 to 365.', 'credit_days', 'invalid_number');
            }
            $credit = $n['value'];
        }
        $listing = $this->optionalDecimal($values['listing_fee_per_unit'] ?? null, 4, 12, 'Listing Fee per Unit', 'listing_fee_per_unit');
        if ($basis === null && $extra === null && $credit === null && $listing === null) {
            throw new ValidationError('A term must set at least one of: margin, extra deduction, credit days, listing fee.', 'margin_basis', 'empty_term');
        }
        $row = [
            'customer_type' => $type, 'account_id' => $accountId, 'account_name' => $accountName, 'variant_id' => $variant === null ? null : strtolower($variant),
            'margin_basis' => $basis, 'margin_value' => $marginValue, 'extra_deduction_pct' => $extra, 'credit_days' => $credit, 'listing_fee_per_unit' => $listing,
            'valid_from' => $this->requiredDate($values['valid_from'] ?? null), 'note' => $this->text($values['note'] ?? null, 60000, 'Note', 'note'),
        ];

        return $this->insert(self::TERMS, $actor, $row, $requestId);
    }

    public function voidChannelTerm(string $actor, string $id, string $reason, ?string $requestId = null): array
    {
        return $this->voidRow($actor, self::TERMS, $id, $reason, $requestId);
    }

    public function channelTerm(string $id): ?array
    {
        return $this->one(self::TERMS, $id);
    }

    /** Terms of one customer type, newest validity first. */
    public function channelTerms(string $customerType, bool $includeVoided = false): array
    {
        return $this->list(self::TERMS, ['customer_type' => $customerType], $includeVoided);
    }

    // ------------------------------------------------------------------ outbound freight

    /** @param array $values customer_type?, account_id?, account_name?, cost_per_carton, valid_from, note? */
    public function addFreightRate(string $actor, array $values, ?string $requestId = null): array
    {
        $this->requireActor($actor);
        $type = $this->customerType($values['customer_type'] ?? null, false);
        [$accountId, $accountName] = $this->account($values['account_id'] ?? null, $values['account_name'] ?? null);
        if ($accountId !== null && $type === null) {
            throw new ValidationError('A rate for one account needs its customer type.', 'customer_type', 'missing_required_field');
        }
        $cost = Values::decimal($values['cost_per_carton'] ?? null, 2, 12);
        if (! $cost['ok'] || $cost['value'] === null) {
            throw new ValidationError('Cost per Carton is required and must be a number (0 or more).', 'cost_per_carton', 'invalid_number');
        }
        $row = [
            'customer_type' => $type, 'account_id' => $accountId, 'account_name' => $accountName, 'cost_per_carton' => $cost['value'],
            'valid_from' => $this->requiredDate($values['valid_from'] ?? null), 'note' => $this->text($values['note'] ?? null, 60000, 'Note', 'note'),
        ];

        return $this->insert(self::FREIGHT, $actor, $row, $requestId);
    }

    public function voidFreightRate(string $actor, string $id, string $reason, ?string $requestId = null): array
    {
        return $this->voidRow($actor, self::FREIGHT, $id, $reason, $requestId);
    }

    public function freightRate(string $id): ?array
    {
        return $this->one(self::FREIGHT, $id);
    }

    public function freightRates(bool $includeVoided = false): array
    {
        return $this->list(self::FREIGHT, [], $includeVoided);
    }

    // ------------------------------------------------------------------ internals

    private function insert(string $table, string $actor, array $row, ?string $requestId): array
    {
        $id = (string) Str::uuid();
        $this->guard(fn () => $this->db->transaction(function () use ($table, $actor, $row, $id, $requestId) {
            $this->db->table($table)->insert(array_merge($row, ['id' => $id, 'entered_by' => $actor, 'entered_at' => Clock::now()]));
            Audit::write($this->db, $actor, $table, $id, 'create', null, $this->one($table, $id), null, $requestId);
        }));

        return $this->one($table, $id);
    }

    private function voidRow(string $actor, string $table, string $id, string $reason, ?string $requestId): array
    {
        $this->requireActor($actor);
        if (trim($reason) === '') {
            throw new ValidationError('A reason is required to void a record.', 'void_reason', 'missing_required_field');
        }
        if (mb_strlen(trim($reason)) > 500) {
            throw new ValidationError('The reason must be at most 500 characters.', 'void_reason', 'too_long');
        }
        $this->guard(fn () => $this->db->transaction(function () use ($actor, $table, $id, $reason, $requestId) {
            $before = $this->one($table, $id, lock: true);
            if (! $before) {
                throw new NotFoundError('This record no longer exists.');
            }
            if ($before['voided_at'] !== null) {
                throw new ConflictError('This record is already voided.', reason: 'already_voided');
            }
            $this->db->table($table)->where('id', $id)->update(['voided_at' => Clock::now(), 'voided_by' => $actor, 'void_reason' => trim($reason)]);
            Audit::write($this->db, $actor, $table, $id, 'void', $before, $this->one($table, $id), trim($reason), $requestId);
        }));

        return $this->one($table, $id);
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

    private function list(string $table, array $where, bool $includeVoided): array
    {
        $query = $this->db->table($table);
        foreach ($where as $column => $value) {
            $query->where($column, $value);
        }
        if (! $includeVoided) {
            $query->whereNull('voided_at');
        }

        return $query->orderByDesc('valid_from')->orderByDesc('entered_at')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function requiredDate(mixed $value): string
    {
        $date = Values::date($value);
        if (! $date['ok'] || $date['value'] === null) {
            throw new ValidationError('Valid From is required (YYYY-MM-DD).', 'valid_from', 'invalid_date');
        }

        return $date['value'];
    }

    private function customerType(mixed $value, bool $required): ?string
    {
        $code = Values::blank($value) ? null : strtolower(trim((string) $value));
        if ($code === null) {
            if ($required) {
                throw new ValidationError('Customer Type is required.', 'customer_type', 'missing_required_field');
            }

            return null;
        }
        if (! $this->db->table('leela_customer_types')->where('code', $code)->exists()) {
            throw new ValidationError("Unknown customer type \"$code\".", 'customer_type', 'unknown_customer_type');
        }

        return $code;
    }

    /** @return array{0: ?string, 1: ?string} account id and the name to remember with it */
    private function account(mixed $id, mixed $name): array
    {
        $id = Values::text($id);
        if ($id === null) {
            return [null, null];
        }
        $customer = Values::isUuid($id) ? $this->db->table('leela_customers')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if (! $customer) {
            throw new ValidationError('The customer account does not exist.', 'account_id', 'unknown_customer');
        }

        return [$customer->id, $this->text($name, 255, 'Account Name', 'account_name') ?? $customer->display_name];
    }

    private function supplier(mixed $value): ?string
    {
        $id = Values::text($value);
        if ($id === null) {
            return null;
        }
        if (! Values::isUuid($id) || ! $this->db->table('leela_suppliers')->where('id', $id)->whereNull('deleted_at')->exists()) {
            throw new ValidationError('The supplier does not exist.', 'supplier_id', 'unknown_supplier');
        }

        return strtolower($id);
    }

    private function optionalDecimal(mixed $value, int $scale, int $precision, string $label, string $field, ?float $max = null): ?string
    {
        if (Values::blank($value)) {
            return null;
        }
        $d = Values::decimal($value, $scale, $precision, $max);
        if (! $d['ok'] || $d['value'] === null) {
            throw new ValidationError("$label must be a number (0 or more".($max !== null ? ", at most $max" : '').').', $field, 'invalid_number');
        }

        return $d['value'];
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
