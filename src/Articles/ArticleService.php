<?php

namespace Leela\Ops\Articles;

use Illuminate\Support\Str;
use Leela\Support\Audit;
use Leela\Support\Clock;
use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Articles: the things Leela buys. One master row per article (`leela_articles`) plus one detail row whose
 * table depends on the kind:
 *
 *  - raw        (old `materials`: kumkuma by the kg, camphor, oils, resins) -> leela_raw_articles
 *  - packaging  (old `packaging_items`: bottles, caps, labels, cartons)   -> leela_packaging_articles
 *
 * Ported from leela-ops app/services/packaging/items.server.js and the materials part of the costing masters.
 * The kind cannot be changed after the article is created. Among live articles of one kind the name
 * (case- and spacing-insensitive) is unique, and the code (the SKU) is unique across all kinds.
 * Rows are returned flat: master columns plus the detail columns of their kind.
 */
final class ArticleService extends RecordService
{
    public const KINDS = ['raw', 'packaging'];

    public const STATUSES = ['active', 'inactive', 'discontinued'];

    public const FILL_UNITS = ['ml', 'g'];

    private const RAW = ['fill_unit', 'density_kg_per_l', 'fill_loss_pct'];

    private const PACKAGING = ['packaging_type', 'material', 'size_text', 'purchase_cost', 'moq', 'current_stock', 'reorder_level', 'lead_time_days'];

    private const MASTER = ['kind', 'code', 'name', 'unit', 'supplier_id', 'hsn_code', 'gst_percent', 'image_path', 'status', 'notes'];

    /** column => [label, max length] */
    private const TEXT = [
        'code' => ['Code', 120], 'unit' => ['Unit', 24], 'hsn_code' => ['HSN Code', 16], 'image_path' => ['Image', 500],
        'notes' => ['Notes', 60000], 'packaging_type' => ['Packaging Type', 120], 'material' => ['Material', 120], 'size_text' => ['Size', 120],
    ];

    protected string $table = 'leela_articles';

    protected string $noun = 'article';

    protected array $searchColumns = ['name', 'code', 'notes'];

    protected string $duplicateMessage = 'Another article already uses this name or code.';

    protected array $checkMessages = [
        'leela_articles_gst_check' => 'GST Percent must be between 0 and 100.',
        'leela_raw_articles_density_check' => 'Density must be above 0 and below 5 kg per litre.',
        'leela_raw_articles_fill_loss_check' => 'Fill Loss must be 0 or more and below 50 percent.',
        'leela_raw_articles_density_required_ck' => 'Density is required for items filled by volume (ml).',
        'leela_packaging_articles_purchase_cost_check' => 'Purchase Cost must be 0 or more.',
        'leela_packaging_articles_moq_check' => 'MOQ must be 0 or more.',
        'leela_packaging_articles_current_stock_check' => 'Current Stock must be 0 or more.',
        'leela_packaging_articles_reorder_level_check' => 'Reorder Level must be 0 or more.',
        'leela_packaging_articles_lead_time_days_check' => 'Lead Time Days must be 0 or more.',
    ];

    protected array $hiddenColumns = ['code_key', 'name_key'];

    public static function normalizeName(?string $name): string
    {
        return mb_strtolower(Values::spaced($name) ?? '');
    }

    /** The article with its detail columns, or null. */
    public function find(string $id, bool $includeDeleted = false): ?array
    {
        $row = parent::find($id, $includeDeleted);
        if (! $row) {
            return null;
        }
        $detail = $this->db->table($this->detailTable($row['kind']))->where('article_id', $id)->first();
        if ($detail) {
            $columns = (array) $detail;
            unset($columns['article_id']);
            $row = array_merge($row, $columns);
        }

        return $row;
    }

    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['status' => 'inactive'], $requestId);
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($partial && $has('kind')) {
            throw new ValidationError('The kind of an article cannot be changed.', 'kind', 'immutable');
        }
        if (! $partial) {
            $kind = Values::enumKey($values['kind'] ?? '');
            if (! in_array($kind, self::KINDS, true)) {
                throw new ValidationError('Kind is required (raw or packaging).', 'kind', 'missing_required_field');
            }
            $data['kind'] = $kind;
        }
        if ($has('name') || ! $partial) {
            $name = Values::spaced($values['name'] ?? null);
            if ($name === null) {
                throw new ValidationError('Name is required.', 'name', 'missing_required_field');
            }
            $data['name'] = $this->limit($name, 200, 'Name', 'name');
        }
        foreach (self::TEXT as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        if ($has('supplier_id')) {
            $supplier = Values::text($values['supplier_id']);
            if ($supplier !== null && ! Values::isUuid($supplier)) {
                throw new ValidationError('Supplier is not a valid id.', 'supplier_id', 'invalid_id');
            }
            $data['supplier_id'] = $supplier;
        }
        if ($has('status')) {
            $status = Values::blank($values['status']) ? 'active' : Values::enumKey($values['status']);
            if (! in_array($status, self::STATUSES, true)) {
                throw new ValidationError("Unknown article status \"{$values['status']}\" (active, inactive or discontinued).", 'status', 'unknown_status');
            }
            $data['status'] = $status;
        }
        $this->decimalField($values, $data, 'gst_percent', 'GST Percent', 2, 5, 100.0);
        // raw items
        if ($has('fill_unit')) {
            $unit = Values::blank($values['fill_unit']) ? null : strtolower(trim((string) $values['fill_unit']));
            if ($unit !== null && ! in_array($unit, self::FILL_UNITS, true)) {
                throw new ValidationError('Fill Unit must be ml or g.', 'fill_unit', 'unknown_unit');
            }
            $data['fill_unit'] = $unit;
        }
        $this->decimalField($values, $data, 'density_kg_per_l', 'Density', 4, 8, 4.9999);
        $this->decimalField($values, $data, 'fill_loss_pct', 'Fill Loss', 2, 5, 49.99);
        // packaging items
        $this->decimalField($values, $data, 'purchase_cost', 'Purchase Cost', 4, 12);
        foreach (['moq' => 'MOQ', 'current_stock' => 'Current Stock', 'reorder_level' => 'Reorder Level', 'lead_time_days' => 'Lead Time Days'] as $column => $label) {
            if ($has($column)) {
                $n = Values::integer($values[$column]);
                if (! $n['ok']) {
                    throw new ValidationError("$label must be a whole number (0 or more).", $column, 'invalid_number');
                }
                $data[$column] = $n['value'];
            }
        }

        return $data;
    }

    private function decimalField(array $values, array &$data, string $column, string $label, int $scale, int $precision, ?float $max = null): void
    {
        if (! array_key_exists($column, $values)) {
            return;
        }
        $parsed = Values::decimal($values[$column], $scale, $precision, $max);
        if (! $parsed['ok']) {
            throw new ValidationError("$label is not a valid number.", $column, 'invalid_number');
        }
        $data[$column] = $parsed['value'];
    }

    protected function check(array $row): void
    {
        $kind = $row['kind'] ?? null;
        $foreign = $kind === 'raw' ? self::PACKAGING : self::RAW;
        foreach ($foreign as $column) {
            if (($row[$column] ?? null) !== null) {
                throw new ValidationError("$column does not apply to a $kind article.", $column, 'wrong_kind');
            }
        }
        if ($kind === 'raw') {
            if (empty($row['fill_unit'])) {
                throw new ValidationError('Fill Unit (ml or g) is required for a raw item.', 'fill_unit', 'missing_required_field');
            }
            if ($row['fill_unit'] === 'ml' && ($row['density_kg_per_l'] ?? null) === null) {
                throw new ValidationError('Density is required for items filled by volume (ml).', 'density_kg_per_l', 'missing_required_field');
            }
            if (($row['density_kg_per_l'] ?? null) !== null && (float) $row['density_kg_per_l'] <= 0) {
                throw new ValidationError('Density must be above 0.', 'density_kg_per_l', 'invalid_number');
            }
        }
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        $live = fn () => $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id);
        if (! empty($row['code']) && $live()->where('code_key', mb_strtolower($row['code']))->exists()) {
            throw new ConflictError("Code \"{$row['code']}\" is already used by another article.", 'code', 'duplicate');
        }
        if (! empty($row['name']) && $live()->where('name_key', $row['kind'].'|'.self::normalizeName($row['name']))->exists()) {
            throw new ConflictError("A {$row['kind']} article named \"{$row['name']}\" already exists.", 'name', 'duplicate');
        }
    }

    protected function beforeDelete(array $row): void
    {
        $uses = $this->db->table('leela_packaging_spec_components as c')
            ->join('leela_packaging_specs as s', 's.id', '=', 'c.spec_id')
            ->where('c.article_id', $row['id'])->whereNull('s.deleted_at')->count();
        if ($uses) {
            throw new ConflictError("This article is used in $uses packaging spec(s); remove it from them first, or deactivate it.");
        }
        $costings = $this->db->table('leela_variant_costings')->where('article_id', $row['id'])->whereNull('deleted_at')->count();
        if ($costings) {
            throw new ConflictError("This article is the raw item of $costings variant costing(s); change those first, or deactivate it.");
        }
        $components = $this->db->table('leela_cost_components')->where('article_id', $row['id'])->whereNull('deleted_at')->count();
        if ($components) {
            throw new ConflictError("This article is linked to $components cost component(s); unlink them first, or deactivate it.");
        }
    }

    protected function insertRow(string $actor, array $data, ?string $clientRequestId, ?string $requestId, ?string $id = null): array
    {
        $id ??= (string) Str::uuid();
        if ($data['kind'] === 'raw') {
            $data += ['fill_loss_pct' => '0.00'];
        }
        $this->check($data);
        $this->uniqueCheck($data, $id);
        [$master, $detail] = $this->split($data);
        $now = Clock::now();
        $this->db->table($this->table)->insert(array_merge($master, [
            'id' => $id, 'client_request_id' => $clientRequestId,
            'created_at' => $now, 'created_by' => $actor, 'updated_at' => $now, 'updated_by' => $actor,
        ]));
        $this->db->table($this->detailTable($data['kind']))->insert(array_merge($detail, ['article_id' => $id]));
        $record = $this->find($id);
        Audit::write($this->db, $actor, $this->table, $id, 'create', null, $record, null, $requestId);

        return $record;
    }

    protected function updateRow(string $actor, string $id, int $expected, array $data, ?string $requestId): array
    {
        $this->lockLive($id);
        $before = $this->find($id);
        $merged = array_merge($before, $data);
        $this->check($merged);
        $this->uniqueCheck($merged, $id);
        [$master, $detail] = $this->split($data, $before['kind']);
        $this->casUpdate($id, $expected, $master, $actor);
        if ($detail) {
            $this->db->table($this->detailTable($before['kind']))->where('article_id', $id)->update($detail);
        }
        $after = $this->find($id);
        $statusChanged = array_key_exists('status', $data) && $data['status'] !== $before['status'];
        Audit::write($this->db, $actor, $this->table, $id, $statusChanged ? 'status_change' : 'update', $before, $after, null, $requestId);

        return $after;
    }

    /** @return array{0: array, 1: array} master columns and detail columns */
    private function split(array $data, ?string $kind = null): array
    {
        $kind ??= $data['kind'];
        $detailColumns = $kind === 'raw' ? self::RAW : self::PACKAGING;

        return [array_intersect_key($data, array_flip(self::MASTER)), array_intersect_key($data, array_flip($detailColumns))];
    }

    private function detailTable(string $kind): string
    {
        return $kind === 'raw' ? 'leela_raw_articles' : 'leela_packaging_articles';
    }
}
