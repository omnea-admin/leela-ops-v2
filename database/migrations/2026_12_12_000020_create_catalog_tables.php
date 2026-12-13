<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2b: Inventory & stock, Products (finished goods).
 *
 * Native products and variants replace the old `shopify_products` / `shopify_variants` mirror tables: Ops no
 * longer depends on Shopify. `shopify_gid` is kept only as the key for the one-way import and the regular sync
 * from Shopify that continues until Shopify is phased out; it is NULL for products created in v2.
 *
 * Table names follow the shared-table rule: leela_ prefix, migrations owned by leela-ops-v2.
 * `leela_pack_formats` keeps its header columns only. The lines of a pack format point at cost components, which
 * belong to phase 3 (finance and costing), so `leela_pack_format_lines` is created there.
 *
 * Also adds the foreign keys the 2a migration deferred (packaging specs and jobs -> products / variants).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_pack_formats (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  name varchar(200) NOT NULL,
  capacity_value decimal(12,3) NULL,
  capacity_unit enum('ml','g') NULL,
  units_per_carton int NULL,
  packing_loss_pct decimal(5,2) NOT NULL DEFAULT 0 COMMENT 'broken jars, spoiled labels and so on, applies to materials, not labour',
  notes text NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  name_key varchar(200) AS (IF(deleted_at IS NULL, LOWER(REGEXP_REPLACE(TRIM(name), '[[:space:]]+', ' ')), NULL)) VIRTUAL,
  CONSTRAINT leela_pack_formats_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_pack_formats_capacity_check CHECK (capacity_value IS NULL OR capacity_value > 0),
  CONSTRAINT leela_pack_formats_units_per_carton_check CHECK (units_per_carton IS NULL OR units_per_carton > 0),
  CONSTRAINT leela_pack_formats_loss_check CHECK (packing_loss_pct >= 0 AND packing_loss_pct < 50),
  CONSTRAINT leela_pack_formats_capacity_pair_ck CHECK ((capacity_value IS NULL) = (capacity_unit IS NULL)),
  CONSTRAINT leela_pack_formats_version_check CHECK (version >= 1),
  CONSTRAINT leela_pack_formats_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  UNIQUE KEY leela_pack_formats_name_uq (name_key),
  UNIQUE KEY leela_pack_formats_client_request_uq (client_request_id),
  KEY leela_pack_formats_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_products (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  name varchar(255) NOT NULL,
  handle varchar(255) CHARACTER SET ascii NOT NULL COMMENT 'url slug',
  product_type varchar(120) NULL,
  description text NULL,
  hsn_code varchar(16) NULL,
  gst_percent decimal(5,2) NULL,
  image_path varchar(500) NULL,
  status enum('draft','active','archived') NOT NULL DEFAULT 'draft',
  shopify_gid varchar(255) CHARACTER SET ascii NULL COMMENT 'import and sync key, NULL for products created here',
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  handle_key varchar(255) CHARACTER SET ascii AS (IF(deleted_at IS NULL, LOWER(handle), NULL)) VIRTUAL,
  CONSTRAINT leela_products_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_products_handle_check CHECK (REGEXP_LIKE(handle, '^[a-z0-9]+(-[a-z0-9]+)*$', 'c')),
  CONSTRAINT leela_products_gst_check CHECK (gst_percent IS NULL OR gst_percent BETWEEN 0 AND 100),
  CONSTRAINT leela_products_version_check CHECK (version >= 1),
  CONSTRAINT leela_products_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  UNIQUE KEY leela_products_handle_uq (handle_key),
  UNIQUE KEY leela_products_shopify_gid_uq (shopify_gid),
  UNIQUE KEY leela_products_client_request_uq (client_request_id),
  KEY leela_products_status_idx (status, name),
  KEY leela_products_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_product_variants (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  product_id char(36) CHARACTER SET ascii NOT NULL,
  title varchar(200) NOT NULL,
  sku varchar(120) NULL,
  barcode varchar(64) NULL,
  price decimal(12,2) NOT NULL DEFAULT 0,
  compare_at_price decimal(12,2) NULL,
  taxable tinyint(1) NOT NULL DEFAULT 1,
  hsn_code varchar(16) NULL,
  weight_grams int NULL,
  pack_format_id char(36) CHARACTER SET ascii NULL,
  position int NOT NULL DEFAULT 0,
  status enum('active','inactive') NOT NULL DEFAULT 'active',
  shopify_gid varchar(255) CHARACTER SET ascii NULL COMMENT 'import and sync key, NULL for variants created here',
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  sku_key varchar(120) AS (IF(deleted_at IS NULL, LOWER(sku), NULL)) VIRTUAL,
  CONSTRAINT leela_product_variants_title_check CHECK (TRIM(title) <> ''),
  CONSTRAINT leela_product_variants_sku_check CHECK (sku IS NULL OR TRIM(sku) <> ''),
  CONSTRAINT leela_product_variants_price_check CHECK (price >= 0),
  CONSTRAINT leela_product_variants_compare_at_check CHECK (compare_at_price IS NULL OR compare_at_price >= 0),
  CONSTRAINT leela_product_variants_weight_check CHECK (weight_grams IS NULL OR weight_grams >= 0),
  CONSTRAINT leela_product_variants_position_check CHECK (position >= 0),
  CONSTRAINT leela_product_variants_version_check CHECK (version >= 1),
  CONSTRAINT leela_product_variants_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  CONSTRAINT leela_product_variants_product_fk FOREIGN KEY (product_id) REFERENCES leela_products (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_product_variants_pack_format_fk FOREIGN KEY (pack_format_id) REFERENCES leela_pack_formats (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_product_variants_sku_uq (sku_key),
  UNIQUE KEY leela_product_variants_shopify_gid_uq (shopify_gid),
  UNIQUE KEY leela_product_variants_client_request_uq (client_request_id),
  KEY leela_product_variants_product_idx (product_id, position),
  KEY leela_product_variants_pack_format_idx (pack_format_id),
  KEY leela_product_variants_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Foreign keys deferred by the 2a migration (packaging specs and jobs point at products and variants).
ALTER TABLE leela_packaging_specs
  ADD CONSTRAINT leela_packaging_specs_product_fk FOREIGN KEY (product_id) REFERENCES leela_products (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  ADD CONSTRAINT leela_packaging_specs_variant_fk FOREIGN KEY (variant_id) REFERENCES leela_product_variants (id) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE leela_packaging_jobs
  ADD CONSTRAINT leela_packaging_jobs_product_fk FOREIGN KEY (product_id) REFERENCES leela_products (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  ADD CONSTRAINT leela_packaging_jobs_variant_fk FOREIGN KEY (variant_id) REFERENCES leela_product_variants (id) ON DELETE RESTRICT ON UPDATE RESTRICT;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE leela_packaging_jobs DROP FOREIGN KEY leela_packaging_jobs_variant_fk, DROP FOREIGN KEY leela_packaging_jobs_product_fk;
ALTER TABLE leela_packaging_specs DROP FOREIGN KEY leela_packaging_specs_variant_fk, DROP FOREIGN KEY leela_packaging_specs_product_fk;
DROP TABLE IF EXISTS leela_product_variants;
DROP TABLE IF EXISTS leela_products;
DROP TABLE IF EXISTS leela_pack_formats;
SQL);
    }
};
