<?php

namespace Leela\Ops\Tests\Catalog;

use Leela\Ops\Catalog\PackFormatService;
use Leela\Ops\Catalog\ProductService;
use Leela\Ops\Catalog\VariantService;
use Leela\Ops\Tests\DatabaseTestCase;
use Leela\Support\ConflictError;
use Leela\Support\ValidationError;

final class CatalogTest extends DatabaseTestCase
{
    private const ACTOR = 'user-1';

    private function products(): ProductService
    {
        return new ProductService(self::$db);
    }

    private function variants(): VariantService
    {
        return new VariantService(self::$db);
    }

    private function formats(): PackFormatService
    {
        return new PackFormatService(self::$db);
    }

    private function product(string $name, array $extra = []): array
    {
        return $this->products()->create(self::ACTOR, array_merge(['name' => $name], $extra))['record'];
    }

    public function test_the_handle_is_made_from_the_name_and_is_unique_among_live_products(): void
    {
        $product = $this->product('Kumkuma Powder');
        $this->assertSame('kumkuma-powder', $product['handle']);
        $this->assertSame('draft', $product['status']);
        $this->assertThrows(ConflictError::class, '/already used/', fn () => $this->product('Another', ['handle' => 'kumkuma-powder']));
        $this->assertThrows(ValidationError::class, '/Handle may contain only/', fn () => $this->product('Bad', ['handle' => 'Not A Handle']));
        $this->assertStringContainsString('leela_products_handle_check', $this->failure(fn () => self::$db->statement("UPDATE leela_products SET handle = 'Bad Handle' WHERE id = '{$product['id']}'")));
    }

    public function test_a_variant_belongs_to_a_product_and_skus_are_unique(): void
    {
        $product = $this->product('Camphor Tablets');
        $small = $this->variants()->create(self::ACTOR, ['product_id' => $product['id'], 'title' => '50 g', 'sku' => 'CT-50', 'price' => '60', 'weight_grams' => 50])['record'];
        $this->assertSame('60.00', $small['price']);
        $this->assertTrue($small['taxable']);
        $this->assertThrows(ConflictError::class, '/already used/', fn () => $this->variants()->create(self::ACTOR, ['product_id' => $product['id'], 'title' => '100 g', 'sku' => 'ct-50']));
        $this->assertThrows(ValidationError::class, '/product does not exist/', fn () => $this->variants()->create(self::ACTOR, ['product_id' => '11111111-1111-4111-8111-111111111111', 'title' => 'x']));
        $this->assertThrows(ValidationError::class, '/cannot be moved/', fn () => $this->variants()->update(self::ACTOR, $small['id'], $small['version'], ['product_id' => $product['id']]));
    }

    public function test_a_product_with_live_variants_cannot_be_deleted(): void
    {
        $product = $this->product('Guarded Product');
        $variant = $this->variants()->create(self::ACTOR, ['product_id' => $product['id'], 'title' => 'One'])['record'];
        $this->assertThrows(ConflictError::class, '/has 1 variant/', fn () => $this->products()->delete(self::ACTOR, $product['id'], $product['version']));
        $this->variants()->delete(self::ACTOR, $variant['id'], $variant['version']);
        $deleted = $this->products()->delete(self::ACTOR, $product['id'], $product['version']);
        $this->assertNotNull($deleted['deleted_at']);
    }

    public function test_pack_formats_need_capacity_and_unit_together(): void
    {
        $format = $this->formats()->create(self::ACTOR, ['name' => 'Jar 100 ml', 'capacity_value' => '100', 'capacity_unit' => 'ml', 'units_per_carton' => 48])['record'];
        $this->assertSame('100.000', $format['capacity_value']);
        $this->assertSame(48, $format['units_per_carton']);
        $this->assertTrue($format['active']);
        $this->assertThrows(ValidationError::class, '/given together/', fn () => $this->formats()->create(self::ACTOR, ['name' => 'Half', 'capacity_value' => '10']));
        $this->assertThrows(ConflictError::class, '/already exists/', fn () => $this->formats()->create(self::ACTOR, ['name' => ' jar  100 ML ']));
    }

    public function test_a_pack_format_used_by_a_variant_cannot_be_deleted(): void
    {
        $format = $this->formats()->create(self::ACTOR, ['name' => 'Pouch 50 g', 'capacity_value' => '50', 'capacity_unit' => 'g'])['record'];
        $product = $this->product('Pouch Product');
        $this->variants()->create(self::ACTOR, ['product_id' => $product['id'], 'title' => '50 g', 'pack_format_id' => $format['id']]);
        $this->assertThrows(ConflictError::class, '/used by 1 variant/', fn () => $this->formats()->delete(self::ACTOR, $format['id'], $format['version']));
        $off = $this->formats()->deactivate(self::ACTOR, $format['id'], $format['version']);
        $this->assertFalse($off['active']);
    }

    public function test_shopify_ids_are_unique_import_keys(): void
    {
        $this->product('Imported One', ['shopify_gid' => 'gid://shopify/Product/1001']);
        $this->assertThrows(ConflictError::class, '/already uses this handle/', fn () => $this->product('Imported Two', ['shopify_gid' => 'gid://shopify/Product/1001']));
    }

    public function test_packaging_specs_and_jobs_now_point_at_real_products(): void
    {
        $this->assertStringContainsString('foreign key', strtolower($this->failure(fn () => self::$db->statement(
            "INSERT INTO leela_packaging_specs (id, name, product_id, status, created_at, created_by, updated_at, updated_by) VALUES (UUID(), 'Orphan', '11111111-1111-4111-8111-111111111111', 'draft', NOW(3), 't', NOW(3), 't')"
        ))));
    }
}
