<?php

namespace Leela\Ops\Costing;

use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Variant costings: which raw article, how much of it, and which pack format make up one sellable variant.
 * Ported from variant_costings. One costing per live variant. The variant is fixed once created; the article must be
 * a raw article, the fill quantity is in that article's fill unit.
 */
final class VariantCostingService extends RecordService
{
    protected string $table = 'leela_variant_costings';

    protected string $noun = 'variant costing';

    protected array $searchColumns = ['display_name', 'item_code', 'notes'];

    protected string $duplicateMessage = 'This variant already has a costing.';

    protected array $checkMessages = [
        'leela_variant_costings_fill_qty_check' => 'Fill Quantity must be above 0.',
        'leela_variant_costings_reference_mrp_check' => 'Reference MRP must be above 0.',
    ];

    protected array $boolColumns = ['active'];

    protected array $hiddenColumns = ['variant_key'];

    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['active' => false], $requestId);
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($partial && $has('variant_id')) {
            throw new ValidationError('A costing cannot be moved to another variant.', 'variant_id', 'immutable');
        }
        foreach (['variant_id' => 'Variant', 'article_id' => 'Raw article', 'pack_format_id' => 'Pack format'] as $column => $label) {
            if ($has($column) || ! $partial) {
                $ref = Values::text($values[$column] ?? null);
                if ($ref === null) {
                    throw new ValidationError("$label is required.", $column, 'missing_required_field');
                }
                if (! Values::isUuid($ref)) {
                    throw new ValidationError("$label is not a valid id.", $column, 'invalid_id');
                }
                $data[$column] = strtolower($ref);
            }
        }
        if ($has('fill_qty') || ! $partial) {
            $qty = Values::decimal($values['fill_qty'] ?? null, 3, 12);
            if (! $qty['ok'] || $qty['value'] === null || (float) $qty['value'] <= 0) {
                throw new ValidationError('Fill Quantity must be a number above 0.', 'fill_qty', 'invalid_number');
            }
            $data['fill_qty'] = $qty['value'];
        }
        if ($has('reference_mrp')) {
            $mrp = Values::decimal($values['reference_mrp'], 2, 12);
            if (! $mrp['ok'] || ($mrp['value'] !== null && (float) $mrp['value'] <= 0)) {
                throw new ValidationError('Reference MRP must be a number above 0.', 'reference_mrp', 'invalid_number');
            }
            $data['reference_mrp'] = $mrp['value'];
        }
        if ($has('display_name')) {
            $name = Values::spaced($values['display_name']);
            $data['display_name'] = $name === null ? null : $this->limit($name, 255, 'Display Name', 'display_name');
        }
        foreach (['item_code' => ['Item Code', 64], 'notes' => ['Notes', 60000]] as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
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

    protected function prepare(array $data, ?array $before, string $actor, ?string $requestId): array
    {
        $extra = [];
        if (! $before) {
            $variant = $this->db->table('leela_product_variants as v')->join('leela_products as p', 'p.id', '=', 'v.product_id')
                ->where('v.id', $data['variant_id'])->whereNull('v.deleted_at')->first(['v.title', 'p.name as product_name']);
            if (! $variant) {
                throw new ValidationError('The variant does not exist.', 'variant_id', 'unknown_variant');
            }
            if (Values::blank($data['display_name'] ?? null)) {
                $extra['display_name'] = trim($variant->product_name.' '.$variant->title);
            }
        } elseif (array_key_exists('display_name', $data) && Values::blank($data['display_name'])) {
            throw new ValidationError('Display Name cannot be empty.', 'display_name', 'missing_required_field');
        }
        if (! empty($data['article_id'])) {
            $article = $this->db->table('leela_articles')->where('id', $data['article_id'])->whereNull('deleted_at')->first();
            if (! $article) {
                throw new ValidationError('The raw article does not exist.', 'article_id', 'unknown_article');
            }
            if ($article->kind !== 'raw') {
                throw new ValidationError("\"{$article->name}\" is not a raw article.", 'article_id', 'wrong_kind');
            }
        }
        if (! empty($data['pack_format_id']) && ! $this->db->table('leela_pack_formats')->where('id', $data['pack_format_id'])->whereNull('deleted_at')->exists()) {
            throw new ValidationError('The pack format does not exist.', 'pack_format_id', 'unknown_pack_format');
        }

        return $extra;
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        if ($this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id)->where('variant_id', $row['variant_id'])->exists()) {
            throw new \Leela\Support\ConflictError('This variant already has a costing.', 'variant_id', 'duplicate');
        }
    }
}
