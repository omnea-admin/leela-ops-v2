<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3a, costing masters and price evidence. MySQL 8.0.16+ form of leela-ops prisma/migrations/20261008090000_costing
 * (the parts that are not receipts or estimates, which phase 2 already holds).
 *
 *  - leela_cost_components (structure, mutable with a version), leela_pack_formats' component lines, leela_variant_costings
 *  - leela_cost_component_prices, leela_channel_terms, leela_outbound_freight_rates: evidence, void-only (trigger),
 *    exactly like leela_article_cost_estimates
 *
 * Differences from the Node schema: no `shop`; Shopify GIDs became real foreign keys (variant, customer, supplier);
 * `material_id` is an article of kind raw; `packaging_item_id` is an article of kind packaging; an evidence row names
 * a customer account by `account_id` (leela_customers) plus the `account_name` it had when the term was entered.
 */
return new class extends Migration
{
    /** Void-only trigger pair for an evidence table: no delete, and an update may only set the void fields once. */
    private function voidOnly(string $table, array $columns): string
    {
        $same = implode(' AND ', array_map(fn ($c) => "NEW.$c <=> OLD.$c", $columns));

        return <<<SQL
CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON $table FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$table rows are append-only and cannot be deleted (void the row instead)';
END;

CREATE TRIGGER {$table}_void_only BEFORE UPDATE ON $table FOR EACH ROW
BEGIN
  IF OLD.voided_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$table row is already voided and cannot change';
  END IF;
  IF NEW.voided_at IS NULL OR NEW.voided_by IS NULL OR TRIM(NEW.voided_by) = '' OR NEW.void_reason IS NULL OR TRIM(NEW.void_reason) = '' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$table rows can only be voided (with who and why), never edited';
  END IF;
  IF NOT ($same) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$table rows are append-only: only the void fields may be set';
  END IF;
END;

SQL;
    }

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_cost_components (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  kind enum('container','label','wad_seal','pvc_sleeve','labour','carton','other') NOT NULL,
  name varchar(200) NOT NULL,
  capacity_value decimal(12,3) NULL,
  capacity_unit enum('ml','g') NULL,
  supplier_id char(36) CHARACTER SET ascii NULL,
  supplier_name varchar(200) NULL COMMENT 'name as it was when entered',
  vendor_sku varchar(120) NULL,
  article_id char(36) CHARACTER SET ascii NULL COMMENT 'optional link to the packaging article this component buys',
  notes text NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  kind_name_key varchar(260) AS (IF(deleted_at IS NULL, CONCAT(kind, '|', LOWER(REGEXP_REPLACE(TRIM(name), '[[:space:]]+', ' '))), NULL)) VIRTUAL,
  CONSTRAINT leela_cost_components_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_cost_components_capacity_check CHECK (capacity_value IS NULL OR capacity_value > 0),
  CONSTRAINT leela_cost_components_capacity_pair_ck CHECK ((capacity_value IS NULL) = (capacity_unit IS NULL)),
  CONSTRAINT leela_cost_components_version_check CHECK (version >= 1),
  CONSTRAINT leela_cost_components_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  CONSTRAINT leela_cost_components_supplier_fk FOREIGN KEY (supplier_id) REFERENCES leela_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_cost_components_article_fk FOREIGN KEY (article_id) REFERENCES leela_articles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_cost_components_kind_name_uq (kind_name_key),
  UNIQUE KEY leela_cost_components_client_request_uq (client_request_id),
  KEY leela_cost_components_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_cost_component_prices (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  component_id char(36) CHARACTER SET ascii NOT NULL,
  unit_cost decimal(14,4) NOT NULL,
  valid_from date NOT NULL,
  source enum('invoice','quote','estimate','rate') NOT NULL,
  supplier_id char(36) CHARACTER SET ascii NULL,
  supplier_name varchar(200) NULL,
  reference varchar(200) NULL,
  note text NULL,
  entered_by varchar(191) NOT NULL,
  entered_at datetime(3) NOT NULL,
  voided_at datetime(3) NULL,
  voided_by varchar(191) NULL,
  void_reason varchar(500) NULL,
  CONSTRAINT leela_cost_component_prices_cost_check CHECK (unit_cost >= 0),
  CONSTRAINT leela_cost_component_prices_entered_by_check CHECK (TRIM(entered_by) <> ''),
  CONSTRAINT leela_cost_component_prices_component_fk FOREIGN KEY (component_id) REFERENCES leela_cost_components (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_cost_component_prices_supplier_fk FOREIGN KEY (supplier_id) REFERENCES leela_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  KEY leela_cost_component_prices_component_idx (component_id, valid_from, entered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_pack_format_lines (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  pack_format_id char(36) CHARACTER SET ascii NOT NULL,
  component_id char(36) CHARACTER SET ascii NOT NULL,
  qty decimal(12,4) NOT NULL DEFAULT 1,
  position int NOT NULL DEFAULT 0,
  CONSTRAINT leela_pack_format_lines_qty_check CHECK (qty > 0),
  CONSTRAINT leela_pack_format_lines_format_fk FOREIGN KEY (pack_format_id) REFERENCES leela_pack_formats (id) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT leela_pack_format_lines_component_fk FOREIGN KEY (component_id) REFERENCES leela_cost_components (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_pack_format_lines_format_component_uq (pack_format_id, component_id),
  KEY leela_pack_format_lines_component_idx (component_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_variant_costings (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  variant_id char(36) CHARACTER SET ascii NOT NULL,
  item_code varchar(64) NULL,
  display_name varchar(255) NOT NULL,
  article_id char(36) CHARACTER SET ascii NOT NULL COMMENT 'the raw article that fills the variant',
  fill_qty decimal(12,3) NOT NULL COMMENT 'in the raw article fill unit (ml or g)',
  pack_format_id char(36) CHARACTER SET ascii NOT NULL,
  reference_mrp decimal(12,2) NULL COMMENT 'MRP from the sheet, used only until the variant has an approved price',
  notes text NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  variant_key char(36) CHARACTER SET ascii AS (IF(deleted_at IS NULL, variant_id, NULL)) VIRTUAL,
  CONSTRAINT leela_variant_costings_display_name_check CHECK (TRIM(display_name) <> ''),
  CONSTRAINT leela_variant_costings_fill_qty_check CHECK (fill_qty > 0),
  CONSTRAINT leela_variant_costings_reference_mrp_check CHECK (reference_mrp IS NULL OR reference_mrp > 0),
  CONSTRAINT leela_variant_costings_version_check CHECK (version >= 1),
  CONSTRAINT leela_variant_costings_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  CONSTRAINT leela_variant_costings_variant_fk FOREIGN KEY (variant_id) REFERENCES leela_product_variants (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_variant_costings_article_fk FOREIGN KEY (article_id) REFERENCES leela_articles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_variant_costings_pack_format_fk FOREIGN KEY (pack_format_id) REFERENCES leela_pack_formats (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_variant_costings_variant_uq (variant_key),
  UNIQUE KEY leela_variant_costings_client_request_uq (client_request_id),
  KEY leela_variant_costings_article_idx (article_id),
  KEY leela_variant_costings_pack_format_idx (pack_format_id),
  KEY leela_variant_costings_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Commercial terms by customer type, optionally narrowed to one account and/or one variant. Resolution is field by
-- field, most specific scope wins (type+account+variant, type+account, type+variant, type); a NULL field inherits.
CREATE TABLE leela_channel_terms (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  customer_type varchar(40) CHARACTER SET ascii NOT NULL,
  account_id char(36) CHARACTER SET ascii NULL,
  account_name varchar(255) NULL COMMENT 'customer name when the term was entered',
  variant_id char(36) CHARACTER SET ascii NULL,
  margin_basis enum('pct_off_mrp','fixed_rs_off_mrp') NULL COMMENT 'pct_off_mrp: buyer pays MRP x (1 - value/100) GST included, fixed_rs_off_mrp: MRP - value',
  margin_value decimal(12,4) NULL,
  extra_deduction_pct decimal(6,3) NULL COMMENT 'backend margin, display, damages: percent of our net revenue ex GST',
  credit_days int NULL,
  listing_fee_per_unit decimal(12,4) NULL,
  valid_from date NOT NULL,
  note text NULL,
  entered_by varchar(191) NOT NULL,
  entered_at datetime(3) NOT NULL,
  voided_at datetime(3) NULL,
  voided_by varchar(191) NULL,
  void_reason varchar(500) NULL,
  CONSTRAINT leela_channel_terms_margin_value_check CHECK (margin_value IS NULL OR margin_value >= 0),
  CONSTRAINT leela_channel_terms_extra_check CHECK (extra_deduction_pct IS NULL OR (extra_deduction_pct >= 0 AND extra_deduction_pct < 60)),
  CONSTRAINT leela_channel_terms_credit_days_check CHECK (credit_days IS NULL OR (credit_days >= 0 AND credit_days <= 365)),
  CONSTRAINT leela_channel_terms_listing_check CHECK (listing_fee_per_unit IS NULL OR listing_fee_per_unit >= 0),
  CONSTRAINT leela_channel_terms_entered_by_check CHECK (TRIM(entered_by) <> ''),
  CONSTRAINT leela_channel_terms_margin_pair_ck CHECK ((margin_basis IS NULL) = (margin_value IS NULL)),
  CONSTRAINT leela_channel_terms_pct_range_ck CHECK (NOT (margin_basis <=> 'pct_off_mrp') OR margin_value < 95),
  CONSTRAINT leela_channel_terms_account_name_ck CHECK (account_id IS NULL OR (account_name IS NOT NULL AND TRIM(account_name) <> '')),
  CONSTRAINT leela_channel_terms_something_ck CHECK (margin_basis IS NOT NULL OR extra_deduction_pct IS NOT NULL OR credit_days IS NOT NULL OR listing_fee_per_unit IS NOT NULL),
  CONSTRAINT leela_channel_terms_type_fk FOREIGN KEY (customer_type) REFERENCES leela_customer_types (code) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_channel_terms_account_fk FOREIGN KEY (account_id) REFERENCES leela_customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_channel_terms_variant_fk FOREIGN KEY (variant_id) REFERENCES leela_product_variants (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  KEY leela_channel_terms_scope_idx (customer_type, valid_from, entered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Outbound freight per carton. Resolution: type+account > type > all customers.
CREATE TABLE leela_outbound_freight_rates (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  customer_type varchar(40) CHARACTER SET ascii NULL,
  account_id char(36) CHARACTER SET ascii NULL,
  account_name varchar(255) NULL COMMENT 'customer name when the rate was entered',
  cost_per_carton decimal(12,2) NOT NULL,
  valid_from date NOT NULL,
  note text NULL,
  entered_by varchar(191) NOT NULL,
  entered_at datetime(3) NOT NULL,
  voided_at datetime(3) NULL,
  voided_by varchar(191) NULL,
  void_reason varchar(500) NULL,
  CONSTRAINT leela_outbound_freight_rates_cost_check CHECK (cost_per_carton >= 0),
  CONSTRAINT leela_outbound_freight_rates_entered_by_check CHECK (TRIM(entered_by) <> ''),
  CONSTRAINT leela_outbound_freight_rates_account_type_ck CHECK (account_id IS NULL OR customer_type IS NOT NULL),
  CONSTRAINT leela_outbound_freight_rates_account_name_ck CHECK (account_id IS NULL OR (account_name IS NOT NULL AND TRIM(account_name) <> '')),
  CONSTRAINT leela_outbound_freight_rates_type_fk FOREIGN KEY (customer_type) REFERENCES leela_customer_types (code) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_outbound_freight_rates_account_fk FOREIGN KEY (account_id) REFERENCES leela_customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  KEY leela_outbound_freight_rates_scope_idx (customer_type, valid_from, entered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL);

        DB::unprepared($this->voidOnly('leela_cost_component_prices', ['id', 'component_id', 'unit_cost', 'valid_from', 'source', 'supplier_id', 'supplier_name', 'reference', 'note', 'entered_by', 'entered_at']));
        DB::unprepared($this->voidOnly('leela_channel_terms', ['id', 'customer_type', 'account_id', 'account_name', 'variant_id', 'margin_basis', 'margin_value', 'extra_deduction_pct', 'credit_days', 'listing_fee_per_unit', 'valid_from', 'note', 'entered_by', 'entered_at']));
        DB::unprepared($this->voidOnly('leela_outbound_freight_rates', ['id', 'customer_type', 'account_id', 'account_name', 'cost_per_carton', 'valid_from', 'note', 'entered_by', 'entered_at']));
    }

    public function down(): void
    {
        DB::unprepared(
            'DROP TABLE IF EXISTS leela_outbound_freight_rates; DROP TABLE IF EXISTS leela_channel_terms; DROP TABLE IF EXISTS leela_variant_costings;'
            .'DROP TABLE IF EXISTS leela_pack_format_lines; DROP TABLE IF EXISTS leela_cost_component_prices; DROP TABLE IF EXISTS leela_cost_components;'
        );
    }
};
