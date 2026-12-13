<?php

namespace Leela\Ops\Costing;

use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Cost components: the things a pack format is made of when it is costed (container, label, seal, sleeve,
 * labour, carton, other). Ported from the cost_components table of the old costing masters.
 *
 * A component can optionally buy a packaging article. Kind plus name is unique among live components. A component
 * used by a live pack format cannot be deleted (deactivate it). Its prices are evidence: see TermsEvidenceService.
 */
final class CostComponentService extends RecordService
{
    public const KINDS = ['container', 'label', 'wad_seal', 'pvc_sleeve', 'labour', 'carton', 'other'];

    public const UNITS = ['ml', 'g'];

    protected string $table = 'leela_cost_components';

    protected string $noun = 'cost component';

    protected array $searchColumns = ['name', 'vendor_sku', 'supplier_name', 'notes'];

    protected string $duplicateMessage = 'Another component of this kind already has this name.';

    protected array $checkMessages = [
        'leela_cost_components_capacity_check' => 'Capacity must be above 0.',
        'leela_cost_components_capacity_pair_ck' => 'Capacity and Capacity Unit must be given together.',
    ];

    protected array $boolColumns = ['active'];

    protected array $hiddenColumns = ['kind_name_key'];

    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['active' => false], $requestId);
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($has('kind') || ! $partial) {
            $kind = Values::enumKey($values['kind'] ?? '');
            if (! in_array($kind, self::KINDS, true)) {
                throw new ValidationError('Kind must be one of: '.implode(', ', self::KINDS).'.', 'kind', 'unknown_kind');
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
        foreach (['vendor_sku' => ['Vendor SKU', 120], 'supplier_name' => ['Supplier Name', 200], 'notes' => ['Notes', 60000]] as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        foreach (['supplier_id' => 'Supplier', 'article_id' => 'Article'] as $column => $label) {
            if ($has($column)) {
                $ref = Values::text($values[$column]);
                if ($ref !== null && ! Values::isUuid($ref)) {
                    throw new ValidationError("$label is not a valid id.", $column, 'invalid_id');
                }
                $data[$column] = $ref === null ? null : strtolower($ref);
            }
        }
        if ($has('capacity_value')) {
            $capacity = Values::decimal($values['capacity_value'], 3, 12);
            if (! $capacity['ok'] || ($capacity['value'] !== null && (float) $capacity['value'] <= 0)) {
                throw new ValidationError('Capacity must be a number above 0.', 'capacity_value', 'invalid_number');
            }
            $data['capacity_value'] = $capacity['value'];
        }
        if ($has('capacity_unit')) {
            $unit = Values::blank($values['capacity_unit']) ? null : strtolower(trim((string) $values['capacity_unit']));
            if ($unit !== null && ! in_array($unit, self::UNITS, true)) {
                throw new ValidationError('Capacity Unit must be ml or g.', 'capacity_unit', 'unknown_unit');
            }
            $data['capacity_unit'] = $unit;
        }
        if ($has('active')) {
            $flag = Values::flag($values['active']);
            if ($flag === null) {
                throw new ValidationError('Active must be yes or no.', 'active', 'invalid_flag');
            }
            $data['active'] = $flag ? 1 : 0;
        }

        return $data;
    }

    protected function check(array $row): void
    {
        if ((($row['capacity_value'] ?? null) === null) !== (($row['capacity_unit'] ?? null) === null)) {
            throw new ValidationError('Capacity and Capacity Unit must be given together.', 'capacity_unit', 'capacity_pair');
        }
    }

    protected function prepare(array $data, ?array $before, string $actor, ?string $requestId): array
    {
        if (! empty($data['supplier_id']) && ! $this->db->table('leela_suppliers')->where('id', $data['supplier_id'])->whereNull('deleted_at')->exists()) {
            throw new ValidationError('The selected supplier does not exist (or was deleted).', 'supplier_id', 'unknown_supplier');
        }
        if (! empty($data['article_id'])) {
            $article = $this->db->table('leela_articles')->where('id', $data['article_id'])->whereNull('deleted_at')->first();
            if (! $article) {
                throw new ValidationError('The selected article does not exist (or was deleted).', 'article_id', 'unknown_article');
            }
            if ($article->kind !== 'packaging') {
                throw new ValidationError("\"{$article->name}\" is not a packaging article.", 'article_id', 'wrong_kind');
            }
        }

        return [];
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        $key = ($row['kind'] ?? '').'|'.mb_strtolower(Values::spaced($row['name'] ?? null) ?? '');
        if (($row['name'] ?? '') !== '' && $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id)->where('kind_name_key', $key)->exists()) {
            throw new ConflictError("A {$row['kind']} component named \"{$row['name']}\" already exists.", 'name', 'duplicate');
        }
    }

    protected function beforeDelete(array $row): void
    {
        $used = $this->db->table('leela_pack_format_lines as l')->join('leela_pack_formats as f', 'f.id', '=', 'l.pack_format_id')
            ->where('l.component_id', $row['id'])->whereNull('f.deleted_at')->count();
        if ($used) {
            throw new ConflictError("This component is used by $used pack format(s); deactivate it instead (or remove it from those formats first).");
        }
    }
}
