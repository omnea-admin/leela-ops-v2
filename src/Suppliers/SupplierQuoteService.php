<?php

namespace Leela\Ops\Suppliers;

use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\ConflictError;
use Leela\Support\NotFoundError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Supplier quotes: a supplier's price for a product (or one variant of it) with a validity window.
 * Ported from leela-ops app/services/supplier-products.server.js.
 *
 * Rules, enforced by the database on every path (the service gives friendly messages first):
 *  - one preferred ACTIVE quote per product/variant; marking a quote preferred un-prefers the others
 *    in the same transaction;
 *  - no two non-inactive quotes of one supplier for one product/variant overlap in time;
 *  - `superseded` is final and needs a Valid Until date;
 *  - the supplier must be a live supplier.
 *
 * Every write first locks the supplier's row, so writes for one supplier happen one at a time.
 */
final class SupplierQuoteService extends RecordService
{
    public const STATUSES = ['active', 'inactive', 'superseded'];

    private const MONEY = ['purchase_price' => 'Purchase Price', 'freight_cost' => 'Freight Cost', 'other_cost' => 'Other Cost', 'landed_cost' => 'Landed Cost'];

    /** column => [label, minimum] */
    private const INTS = ['moq' => ['MOQ', 0], 'order_multiple' => ['Order Multiple', 1], 'lead_time_days' => ['Lead Time Days', 0]];

    protected string $table = 'leela_supplier_products';

    protected string $noun = 'supplier quote';

    protected array $searchColumns = ['supplier_product_ref', 'supplier_sku', 'notes'];

    protected string $duplicateMessage = 'Another quote for this product/variant is already the preferred active quote.';

    protected array $checkMessages = [
        'leela_supplier_products_no_overlap' => 'This supplier already has a quote for this product/variant whose validity overlaps these dates. Close the other quote first (or use Change Price).',
        'leela_supplier_products_validity_ck' => 'Valid Until must be on or after Valid From.',
        'leela_sp_superseded_ck' => 'A superseded quote needs a Valid Until date.',
        'leela_supplier_products_tax_rate_check' => 'Tax Rate must be between 0 and 100.',
        'leela_supplier_products_order_multiple_check' => 'Order Multiple must be at least 1.',
    ];

    protected array $boolColumns = ['preferred'];

    protected array $intColumns = ['version', 'moq', 'order_multiple', 'lead_time_days'];

    protected array $hiddenColumns = ['preferred_key'];

    /** Deactivate a quote (status inactive, not preferred). */
    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['status' => 'inactive', 'preferred' => false], $requestId);
    }

    /**
     * Change Price as one transaction: the old quote is closed (Valid Until = effective_from − 1 day,
     * superseded, not preferred) and a new active quote opens on effective_from with the new costs
     * (blank = keep the old value). The new quote stays preferred only if the old one was preferred and active.
     *
     * @param  array  $values  purchase_price (required), effective_from (required), freight_cost?, other_cost?, landed_cost?, change_notes?
     * @return array{superseded: array, created: array}
     */
    public function changePrice(string $actor, string $id, mixed $version, array $values, ?string $requestId = null): array
    {
        $input = ['purchase_price' => $values['purchase_price'] ?? '', 'valid_from' => trim((string) ($values['effective_from'] ?? ''))];
        foreach (['freight_cost', 'other_cost', 'landed_cost'] as $key) {
            if (! Values::blank($values[$key] ?? null)) {
                $input[$key] = $values[$key];
            }
        }
        if (Values::blank($input['valid_from'])) {
            throw new ValidationError('Effective From is required.', 'effective_from', 'missing_required_field');
        }
        $new = $this->parse($input, true);
        if ($new['purchase_price'] === null) {
            throw new ValidationError('New Purchase Price is required.', 'purchase_price', 'missing_required_field');
        }
        $expected = $this->validVersion($version);
        try {
            return $this->db->transaction(function () use ($actor, $id, $expected, $new, $values, $requestId) {
                $peek = $this->find($id);
                if (! $peek) {
                    throw new NotFoundError('This supplier quote no longer exists.');
                }
                $this->lockSupplier($peek['supplier_id']);
                $old = $this->lockLive($id);
                if ($old['status'] === 'superseded') {
                    throw new ConflictError('This quote was already superseded; change the price of its newest quote.');
                }
                if ($new['valid_from'] <= $old['valid_from']) {
                    throw new ValidationError("Effective From must be after the current quote's Valid From ({$old['valid_from']}).", 'effective_from');
                }
                $closedUntil = (new \DateTimeImmutable($new['valid_from']))->modify('-1 day')->format('Y-m-d');
                $this->casUpdate($id, $expected, ['valid_until' => $closedUntil, 'status' => 'superseded', 'preferred' => 0], $actor);

                $newId = (string) Str::uuid();
                $note = trim((string) ($values['change_notes'] ?? ''));
                $carry = array_intersect_key($old, array_flip(['supplier_id', 'product_id', 'variant_id', 'supplier_sku', 'tax_rate', 'moq', 'order_multiple', 'lead_time_days', 'last_purchase_date']));
                $created = $this->insertRow($actor, array_merge($carry, [
                    'supplier_product_ref' => ($old['supplier_product_ref'] ?: 'SP').'-'.strtoupper(base_convert((string) (int) (microtime(true) * 1000), 10, 36)),
                    'purchase_price' => $new['purchase_price'],
                    'freight_cost' => $new['freight_cost'] ?? $old['freight_cost'],
                    'other_cost' => $new['other_cost'] ?? $old['other_cost'],
                    'landed_cost' => $new['landed_cost'] ?? $old['landed_cost'],
                    'valid_from' => $new['valid_from'],
                    'valid_until' => null,
                    'preferred' => (int) ($old['preferred'] && $old['status'] === 'active'),
                    'status' => 'active',
                    'notes' => implode("\n", array_filter([$old['notes'], $note])) ?: null,
                ]), null, $requestId, $newId, auditNote: "price change of $id");

                $this->db->table($this->table)->where('id', $id)->update(['superseded_by_id' => $newId]);
                $superseded = $this->find($id);
                Audit::write($this->db, $actor, $this->table, $id, 'supersede', $old, $superseded, "superseded by $newId from {$new['valid_from']}", $requestId);

                return ['superseded' => $superseded, 'created' => $created];
            });
        } catch (\Throwable $error) {
            throw $this->mapError($error);
        }
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        foreach (['supplier_product_ref' => ['Reference', 64], 'supplier_sku' => ['Supplier SKU', 120], 'notes' => ['Notes', 60000]] as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        foreach (['supplier_id' => 'Supplier', 'product_id' => 'Product'] as $column => $label) {
            if ($has($column) || ! $partial) {
                $ref = Values::text($values[$column] ?? null);
                if ($ref === null) {
                    throw new ValidationError("$label is required.", $column, 'missing_required_field');
                }
                if (! Values::isUuid($ref)) {
                    throw new ValidationError("$label must be a ".strtolower($label).' record.', $column, 'invalid_reference');
                }
                $data[$column] = strtolower($ref);
            }
        }
        if ($has('variant_id')) {
            $ref = Values::text($values['variant_id']);
            if ($ref !== null && ! Values::isUuid($ref)) {
                // Never widened to "all variants" by mistake.
                throw new ValidationError('Variant must be a variant record or empty (all variants).', 'variant_id', 'invalid_reference');
            }
            $data['variant_id'] = $ref === null ? null : strtolower($ref);
        }
        foreach (self::MONEY as $column => $label) {
            if ($has($column)) {
                $d = Values::decimal($values[$column], scale: 4, precision: 14);
                if (! $d['ok']) {
                    throw new ValidationError("$label must be a number (0 or more).", $column, 'invalid_number');
                }
                $data[$column] = $d['value'];
            }
        }
        if ($has('tax_rate')) {
            $d = Values::decimal($values['tax_rate'], scale: 2, max: 100);
            if (! $d['ok']) {
                throw new ValidationError('Tax Rate must be a number between 0 and 100.', 'tax_rate', 'invalid_number');
            }
            $data['tax_rate'] = $d['value'];
        }
        foreach (self::INTS as $column => [$label, $min]) {
            if ($has($column)) {
                $n = Values::integer($values[$column], $min);
                if (! $n['ok']) {
                    throw new ValidationError("$label must be a whole number ($min or more).", $column, 'invalid_number');
                }
                $data[$column] = $n['value'];
            }
        }
        if ($has('valid_from') || ! $partial) {
            $raw = $values['valid_from'] ?? null;
            $d = Values::date($raw);
            if (Values::blank($raw)) {
                throw new ValidationError($partial ? 'Valid From cannot be cleared.' : 'Valid From is required.', 'valid_from', 'missing_required_field');
            }
            if (! $d['ok']) {
                throw new ValidationError("Valid From \"$raw\" is not a date (YYYY-MM-DD).", 'valid_from', 'invalid_date');
            }
            $data['valid_from'] = $d['value'];
        }
        foreach (['valid_until' => 'Valid Until', 'last_purchase_date' => 'Last Purchase Date'] as $column => $label) {
            if ($has($column)) {
                $d = Values::date($values[$column]);
                if (! $d['ok']) {
                    throw new ValidationError("$label \"{$values[$column]}\" is not a date (YYYY-MM-DD).", $column, 'invalid_date');
                }
                $data[$column] = $d['value'];
            }
        }
        if ($has('preferred')) {
            $flag = Values::flag($values['preferred']);
            if ($flag === null) {
                throw new ValidationError("Preferred \"{$values['preferred']}\" is not true/false.", 'preferred', 'invalid_flag');
            }
            $data['preferred'] = (int) $flag;
        }
        if ($has('status')) {
            if (Values::blank($values['status'])) {
                $data['status'] = 'active';
            } else {
                $status = Values::enumKey($values['status']);
                if (! in_array($status, self::STATUSES, true)) {
                    throw new ValidationError("Unknown quote status \"{$values['status']}\" (active, inactive or superseded).", 'status', 'unknown_status');
                }
                $data['status'] = $status;
            }
        }

        return $data;
    }

    protected function check(array $row): void
    {
        if (! empty($row['valid_until']) && ! empty($row['valid_from']) && $row['valid_until'] < $row['valid_from']) {
            throw new ValidationError('Valid Until must be on or after Valid From.', 'valid_until');
        }
        if (($row['status'] ?? 'active') === 'superseded' && empty($row['valid_until'])) {
            throw new ValidationError('A superseded quote needs a Valid Until date.', 'valid_until');
        }
    }

    protected function prepare(array $data, ?array $before, string $actor, ?string $requestId): array
    {
        $supplierId = $data['supplier_id'] ?? $before['supplier_id'];
        if (! $this->lockSupplier($supplierId)) {
            throw new ValidationError('The selected supplier does not exist (or was deleted).', 'supplier_id');
        }
        if ($before && $before['status'] === 'superseded') {
            // `superseded` is final: its status and window no longer change.
            if (array_key_exists('status', $data) && $data['status'] !== 'superseded') {
                throw new ConflictError('A superseded quote cannot be re-activated; use Change Price or create a new quote.');
            }
            if (array_key_exists('valid_until', $data) && $data['valid_until'] !== $before['valid_until']) {
                throw new ConflictError('The validity of a superseded quote cannot change.');
            }
        }
        $merged = array_merge($before ?? [], $data);
        if (! empty($merged['preferred']) && ($merged['status'] ?? 'active') === 'active') {
            $this->unpreferSiblings($merged['product_id'], $merged['variant_id'] ?? null, $before['id'] ?? null, $actor, $requestId);
        }

        return [];
    }

    protected function statusesMatching(string $needle): array
    {
        return array_values(array_filter(self::STATUSES, fn ($s) => str_contains($s, mb_strtolower($needle))));
    }

    protected function insertRow(string $actor, array $data, ?string $clientRequestId, ?string $requestId, ?string $id = null, ?string $auditNote = null): array
    {
        if ($auditNote === null) {
            return parent::insertRow($actor, $data, $clientRequestId, $requestId, $id);
        }
        // Change Price: the caller already holds the locks and has un-preferred the old quote.
        $this->check($data);
        $now = \Leela\Support\Clock::now();
        $this->db->table($this->table)->insert(array_merge($data, [
            'id' => $id, 'client_request_id' => $clientRequestId,
            'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
        ]));
        $record = $this->find($id);
        Audit::write($this->db, $actor, $this->table, $id, 'create', null, $record, $auditNote, $requestId);

        return $record;
    }

    /** Lock the live supplier row for this transaction. False when it does not exist. */
    private function lockSupplier(?string $supplierId): bool
    {
        return Values::isUuid($supplierId)
            && $this->db->table('leela_suppliers')->where('id', $supplierId)->whereNull('deleted_at')->lockForUpdate()->exists();
    }

    /** Un-prefer the other preferred active quotes of a product/variant (each change audited). */
    private function unpreferSiblings(string $productId, ?string $variantId, ?string $exceptId, string $actor, ?string $requestId): void
    {
        $query = $this->db->table($this->table)->where('product_id', $productId)->where('preferred', 1)->where('status', 'active')->whereNull('deleted_at');
        $variantId === null ? $query->whereNull('variant_id') : $query->where('variant_id', $variantId);
        if ($exceptId) {
            $query->where('id', '<>', $exceptId);
        }
        foreach ($query->lockForUpdate()->get() as $raw) {
            $before = $this->row($raw);
            $this->casUpdate($before['id'], $before['version'], ['preferred' => 0], $actor);
            Audit::write($this->db, $actor, $this->table, $before['id'], 'update', $before, $this->find($before['id']), 'un-preferred: quote '.($exceptId ?? '(new)').' is now preferred', $requestId);
        }
    }
}
