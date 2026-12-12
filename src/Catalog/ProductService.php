<?php

namespace Leela\Ops\Catalog;

use Leela\Support\ConflictError;
use Leela\Support\RecordService;
use Leela\Support\ValidationError;
use Leela\Support\Values;

/**
 * Products (finished goods). Replaces the Shopify product mirror: the handle (url slug) is unique among live
 * products; when it is not given it is made from the name. A product with live variants cannot be deleted.
 */
final class ProductService extends RecordService
{
    public const STATUSES = ['draft', 'active', 'archived'];

    protected string $table = 'leela_products';

    protected string $noun = 'product';

    protected array $searchColumns = ['name', 'handle', 'product_type', 'description'];

    protected string $duplicateMessage = 'Another product already uses this handle (or Shopify id).';

    protected array $checkMessages = [
        'leela_products_handle_check' => 'Handle may contain only lowercase letters, digits and single hyphens.',
        'leela_products_gst_check' => 'GST Percent must be between 0 and 100.',
    ];

    protected array $hiddenColumns = ['handle_key'];

    /** "Kumkuma Powder 100 g" -> "kumkuma-powder-100-g". */
    public static function slug(string $text): string
    {
        $ascii = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text));

        return trim($ascii, '-');
    }

    public function archive(string $actor, string $id, mixed $version, ?string $requestId = null): array
    {
        return $this->update($actor, $id, $version, ['status' => 'archived'], $requestId);
    }

    protected function parse(array $values, bool $partial): array
    {
        $has = fn (string $key) => array_key_exists($key, $values);
        $data = [];
        if ($has('name') || ! $partial) {
            $name = Values::spaced($values['name'] ?? null);
            if ($name === null) {
                throw new ValidationError('Name is required.', 'name', 'missing_required_field');
            }
            $data['name'] = $this->limit($name, 255, 'Name', 'name');
        }
        if ($has('handle') || ! $partial) {
            $handle = Values::blank($values['handle'] ?? null) ? self::slug($data['name'] ?? '') : strtolower(trim((string) $values['handle']));
            if ($handle === '' || ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $handle)) {
                throw new ValidationError('Handle may contain only lowercase letters, digits and single hyphens.', 'handle', 'invalid_handle');
            }
            $data['handle'] = $this->limit($handle, 255, 'Handle', 'handle');
        }
        foreach (['product_type' => ['Product Type', 120], 'description' => ['Description', 60000], 'hsn_code' => ['HSN Code', 16], 'image_path' => ['Image', 500], 'shopify_gid' => ['Shopify id', 255]] as $column => [$label, $max]) {
            if ($has($column)) {
                $data[$column] = $this->limit(Values::text($values[$column]), $max, $label, $column);
            }
        }
        if ($has('gst_percent')) {
            $gst = Values::decimal($values['gst_percent'], 2, 5, 100.0);
            if (! $gst['ok']) {
                throw new ValidationError('GST Percent must be a number between 0 and 100.', 'gst_percent', 'invalid_number');
            }
            $data['gst_percent'] = $gst['value'];
        }
        if ($has('status')) {
            $status = Values::blank($values['status']) ? 'draft' : Values::enumKey($values['status']);
            if (! in_array($status, self::STATUSES, true)) {
                throw new ValidationError("Unknown product status \"{$values['status']}\" (draft, active or archived).", 'status', 'unknown_status');
            }
            $data['status'] = $status;
        }

        return $data;
    }

    protected function uniqueCheck(array $row, string $id): void
    {
        if (! empty($row['handle']) && $this->db->table($this->table)->whereNull('deleted_at')->where('id', '<>', $id)->where('handle_key', $row['handle'])->exists()) {
            throw new ConflictError("Handle \"{$row['handle']}\" is already used by another product.", 'handle', 'duplicate');
        }
    }

    protected function beforeDelete(array $row): void
    {
        $variants = $this->db->table('leela_product_variants')->where('product_id', $row['id'])->whereNull('deleted_at')->count();
        if ($variants) {
            throw new ConflictError("This product has $variants variant(s); delete them first, or archive the product.");
        }
    }

    protected function statusesMatching(string $needle): array
    {
        return array_values(array_filter(self::STATUSES, fn ($s) => str_contains($s, mb_strtolower($needle))));
    }
}
