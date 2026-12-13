<?php

namespace Leela\Ops\Catalog;

use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Product variants (the sellable sizes: 50 g, 100 g, 1 kg). SKU is unique among live variants, ignoring case.
 * A variant belongs to one live product for its whole life; use list(filters: ['product_id' => ...]).
 * Stock quantities are not stored here: they live in the inventory ledger.
 */
final class VariantService extends RecordService
{
    public const STATUSES = ['active', 'inactive'];

    protected string $table = 'leela_product_variants';

    protected string $noun = 'variant';

    protected array $searchColumns = ['title', 'sku', 'barcode'];

    protected string $duplicateMessage = 'Another variant already uses this SKU (or Shopify id).';

    protected array $checkMessages = [
        'leela_product_variants_price_check' => 'Price must be 0 or more.',
        'leela_product_variants_compare_at_check' => 'Compare-at price must be 0 or more.',
        'leela_product_variants_weight_check' => 'Weight must be 0 or more.',
    ];

    protected array $boolColumns = ['taxable'];

    protected array $intColumns = ['version', 'weight_grams', 'position'];

    protected array $hiddenColumns = ['sku_key'];

    public function deactivate(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['status' => 'inactive'], $requestId);
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($partial && $has('product_id')) {
            throw new ValidationError('A variant cannot be moved to another product.', 'product_id', 'immutable');
        }
        if (! $partial) {
            $product = $values['product_id'] ?? null;
            if (! Values::isUuid($product) || ! $this->db->table('leela_products')->where('id', $product)->whereNull('deleted_at')->exists()) {
                throw new ValidationError('The product does not exist.', 'product_id', 'unknown_product');
            }
            $data['product_id'] = $product;
        }
        if ($has('title') || ! $partial) {
            $title = Values::spaced($values['title'] ?? null);
            if ($title === null) {
                throw new ValidationError('Title is required.', 'title', 'missing_required_field');
            }
            $data['title'] = $this->limit($title, 200, 'Title', 'title');
        }
        foreach (['sku' => ['SKU', 120], 'barcode' => ['Barcode', 64], 'hsn_code' => ['HSN Code', 16], 'shopify_gid' => ['Shopify id', 255]] as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        foreach (['price' => 'Price', 'compare_at_price' => 'Compare-at price'] as $column => $label) {
            if ($has($column)) {
                $money = Values::decimal($values[$column], 2, 12);
                if (! $money['ok'] || ($column === 'price' && $money['value'] === null)) {
                    throw new ValidationError("$label must be a number (0 or more).", $column, 'invalid_number');
                }
                $data[$column] = $money['value'];
            }
        }
        foreach (['weight_grams' => 'Weight (g)', 'position' => 'Position'] as $column => $label) {
            if ($has($column)) {
                $n = Values::integer($values[$column]);
                if (! $n['ok'] || ($column === 'position' && $n['value'] === null)) {
                    throw new ValidationError("$label must be a whole number (0 or more).", $column, 'invalid_number');
                }
                $data[$column] = $n['value'];
            }
        }
        if ($has('taxable')) {
            $flag = Values::flag($values['taxable']);
            if ($flag === null) {
                throw new ValidationError('Taxable must be yes or no.', 'taxable', 'invalid_flag');
            }
            $data['taxable'] = $flag ? 1 : 0;
        }
        if ($has('pack_format_id')) {
            $format = Values::text($values['pack_format_id']);
            if ($format !== null && (! Values::isUuid($format) || ! $this->db->table('leela_pack_formats')->where('id', $format)->whereNull('deleted_at')->exists())) {
                throw new ValidationError('The pack format does not exist.', 'pack_format_id', 'unknown_pack_format');
            }
            $data['pack_format_id'] = $format;
        }
        if ($has('status')) {
            $status = Values::blank($values['status']) ? 'active' : Values::enumKey($values['status']);
            if (! in_array($status, self::STATUSES, true)) {
                throw new ValidationError("Unknown variant status \"{$values['status']}\" (active or inactive).", 'status', 'unknown_status');
            }
            $data['status'] = $status;
        }

        return $data;
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        if (! empty($row['sku']) && $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id)->where('sku_key', mb_strtolower($row['sku']))->exists()) {
            throw new ConflictError("SKU \"{$row['sku']}\" is already used by another variant.", 'sku', 'duplicate');
        }
    }

    protected function statusesMatching(string $needle): array
    {
        return array_values(array_filter(self::STATUSES, fn ($s) => str_contains($s, mb_strtolower($needle))));
    }
}
