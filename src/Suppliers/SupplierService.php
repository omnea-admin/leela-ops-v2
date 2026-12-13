<?php

namespace Leela\Ops\Suppliers;

use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Suppliers. Ported from leela-ops app/services/suppliers.server.js.
 *
 * Among live suppliers the code (case-insensitive) and the name (case- and spacing-insensitive) are
 * unique. A supplier with live quotes cannot be deleted; deactivate it instead.
 */
final class SupplierService extends RecordService
{
    public const STATUSES = ['active', 'inactive', 'blocked'];

    public const GSTIN_RE = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    /** column => [label, max length] */
    private const TEXT = [
        'supplier_code' => ['Supplier Code', 64], 'contact_person' => ['Contact Person', 200], 'phone' => ['Phone', 40],
        'email' => ['Email', 200], 'address' => ['Address', 60000], 'city' => ['City', 120], 'state' => ['State', 120],
        'pincode' => ['Pincode', 12], 'payment_terms' => ['Payment Terms', 200], 'moq_notes' => ['MOQ Notes', 60000],
        'notes' => ['Notes', 60000],
    ];

    protected string $table = 'leela_suppliers';

    protected string $noun = 'supplier';

    protected array $searchColumns = ['name', 'supplier_code', 'contact_person', 'phone', 'email', 'gstin', 'city', 'state', 'notes'];

    protected string $duplicateMessage = 'Another supplier already uses this Supplier Code or name.';

    protected array $checkMessages = [
        'leela_suppliers_gstin_ck' => 'GSTIN must be a valid 15-character GSTIN.',
        'leela_suppliers_lead_time_days_check' => 'Lead Time Days must be 0 or more.',
    ];

    protected array $intColumns = ['version', 'lead_time_days'];

    protected array $hiddenColumns = ['code_key', 'name_key'];

    public static function normalizeName(?string $name): string
    {
        return mb_strtolower(Values::spaced($name) ?? '');
    }

    /** Deactivate (status inactive): the non-destructive alternative to deletion. */
    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['status' => 'inactive'], $requestId);
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($has('name') || ! $partial) {
            $name = Values::spaced($values['name'] ?? null);
            if ($name === null) {
                throw new ValidationError('Supplier Name is required.', 'name', 'missing_required_field');
            }
            $data['name'] = $this->limit($name, 200, 'Supplier Name', 'name');
        }
        foreach (self::TEXT as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        if ($has('gstin')) {
            $gstin = Values::blank($values['gstin']) ? null : strtoupper(preg_replace('/\s+/', '', (string) $values['gstin']));
            if ($gstin !== null && ! preg_match(self::GSTIN_RE, $gstin)) {
                throw new ValidationError('GSTIN "'.trim((string) $values['gstin']).'" is not a valid 15-character GSTIN.', 'gstin', 'invalid_gstin');
            }
            $data['gstin'] = $gstin;
        }
        if ($has('lead_time_days')) {
            $n = Values::integer($values['lead_time_days']);
            if (! $n['ok']) {
                throw new ValidationError('Lead Time Days must be a whole number (0 or more).', 'lead_time_days', 'invalid_number');
            }
            $data['lead_time_days'] = $n['value'];
        }
        if ($has('status')) {
            if (Values::blank($values['status'])) {
                $data['status'] = 'active';
            } else {
                $status = Values::enumKey($values['status']);
                if (! in_array($status, self::STATUSES, true)) {
                    throw new ValidationError("Unknown supplier status \"{$values['status']}\" (active, inactive or blocked).", 'status', 'unknown_status');
                }
                $data['status'] = $status;
            }
        }

        return $data;
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        $live = fn () => $this->db->table('leela_suppliers')->whereNull('deleted_at')->where('id', '<>', $id);
        if (! empty($row['supplier_code']) && $live()->whereRaw('LOWER(supplier_code) = ?', [mb_strtolower($row['supplier_code'])])->exists()) {
            throw new ConflictError("Supplier Code \"{$row['supplier_code']}\" is already used by another supplier.", 'supplier_code', 'duplicate');
        }
        if (! empty($row['name']) && $live()->where('name_key', self::normalizeName($row['name']))->exists()) {
            throw new ConflictError("A supplier named \"{$row['name']}\" already exists.", 'name', 'duplicate');
        }
    }

    protected function beforeDelete(array $row): void
    {
        $quotes = $this->db->table('leela_supplier_products')->where('supplier_id', $row['id'])->whereNull('deleted_at')->count();
        if ($quotes) {
            throw new ConflictError("This supplier has $quotes supplier-product quote(s); deactivate the supplier instead (or delete those quotes first).");
        }
        $articles = $this->db->table('leela_articles')->where('supplier_id', $row['id'])->whereNull('deleted_at')->count();
        if ($articles) {
            throw new ConflictError("This supplier is the usual supplier of $articles article(s); deactivate the supplier instead (or change those articles first).");
        }
    }

    protected function statusesMatching(string $needle): array
    {
        return array_values(array_filter(self::STATUSES, fn ($s) => str_contains($s, mb_strtolower($needle))));
    }
}
