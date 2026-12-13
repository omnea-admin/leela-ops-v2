<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Suppliers and supplier quotes (a supplier's price for a product or one of its variants, valid for a
 * date range). MySQL 8.0.16+ form of leela-ops prisma/migrations/20260930090000_suppliers:
 *
 *  - "unique among live rows" (PostgreSQL partial unique indexes) is a generated *_key column that is
 *    NULL for rows outside the rule, with a plain unique index on it;
 *  - "no overlapping validity for one supplier + product/variant" (PostgreSQL exclusion constraint) is a
 *    pair of triggers that refuse the write with the message `leela_supplier_products_no_overlap`. The service also
 *    locks the supplier row first, so writes for one supplier happen one at a time;
 *  - product_id / variant_id reference leela_products / leela_product_variants;
 *  - the supplier foreign keys that phase 2 left open (leela_articles and the cost evidence tables) are added here;
 *  - every table, constraint, key and trigger carries the leela_ prefix (constraint names are shared by the whole database).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_suppliers (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  supplier_code varchar(64) NULL,
  name varchar(200) NOT NULL,
  contact_person varchar(200) NULL,
  phone varchar(40) NULL,
  email varchar(200) NULL,
  gstin char(15) NULL,
  address text NULL,
  city varchar(120) NULL,
  state varchar(120) NULL,
  pincode varchar(12) NULL,
  payment_terms varchar(200) NULL,
  lead_time_days int NULL,
  moq_notes text NULL,
  status enum('active','inactive','blocked') NOT NULL DEFAULT 'active',
  notes text NULL,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  code_key varchar(64) AS (IF(deleted_at IS NULL, LOWER(supplier_code), NULL)) VIRTUAL,
  name_key varchar(200) AS (IF(deleted_at IS NULL, LOWER(REGEXP_REPLACE(TRIM(name), '[[:space:]]+', ' ')), NULL)) VIRTUAL,
  CONSTRAINT leela_suppliers_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_suppliers_code_check CHECK (supplier_code IS NULL OR TRIM(supplier_code) <> ''),
  CONSTRAINT leela_suppliers_lead_time_days_check CHECK (lead_time_days >= 0),
  CONSTRAINT leela_suppliers_version_check CHECK (version >= 1),
  CONSTRAINT leela_suppliers_gstin_ck CHECK (gstin IS NULL OR REGEXP_LIKE(gstin, '^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$', 'c')),
  CONSTRAINT leela_suppliers_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  UNIQUE KEY leela_suppliers_code_uq (code_key),
  UNIQUE KEY leela_suppliers_name_uq (name_key),
  UNIQUE KEY leela_suppliers_client_request_uq (client_request_id),
  KEY leela_suppliers_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_supplier_products (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  supplier_product_ref varchar(64) NULL,
  supplier_id char(36) CHARACTER SET ascii NOT NULL,
  product_id char(36) CHARACTER SET ascii NOT NULL,
  variant_id char(36) CHARACTER SET ascii NULL COMMENT 'NULL = the quote covers every variant of the product',
  supplier_sku varchar(120) NULL,
  purchase_price decimal(14,4) NULL,
  tax_rate decimal(5,2) NULL,
  freight_cost decimal(14,4) NULL,
  other_cost decimal(14,4) NULL,
  landed_cost decimal(14,4) NULL,
  moq int NULL,
  order_multiple int NULL,
  lead_time_days int NULL,
  valid_from date NOT NULL,
  valid_until date NULL,
  preferred tinyint(1) NOT NULL DEFAULT 0,
  status enum('active','inactive','superseded') NOT NULL DEFAULT 'active',
  superseded_by_id char(36) CHARACTER SET ascii NULL,
  last_purchase_date date NULL,
  notes text NULL,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  preferred_key varchar(80) CHARACTER SET ascii AS (IF(preferred = 1 AND status = 'active' AND deleted_at IS NULL, CONCAT(product_id, '|', IFNULL(variant_id, '')), NULL)) VIRTUAL,
  CONSTRAINT leela_supplier_products_purchase_price_check CHECK (purchase_price >= 0),
  CONSTRAINT leela_supplier_products_tax_rate_check CHECK (tax_rate BETWEEN 0 AND 100),
  CONSTRAINT leela_supplier_products_freight_cost_check CHECK (freight_cost >= 0),
  CONSTRAINT leela_supplier_products_other_cost_check CHECK (other_cost >= 0),
  CONSTRAINT leela_supplier_products_landed_cost_check CHECK (landed_cost >= 0),
  CONSTRAINT leela_supplier_products_moq_check CHECK (moq >= 0),
  CONSTRAINT leela_supplier_products_order_multiple_check CHECK (order_multiple > 0),
  CONSTRAINT leela_supplier_products_lead_time_days_check CHECK (lead_time_days >= 0),
  CONSTRAINT leela_supplier_products_version_check CHECK (version >= 1),
  CONSTRAINT leela_supplier_products_validity_ck CHECK (valid_until IS NULL OR valid_until >= valid_from),
  CONSTRAINT leela_sp_superseded_ck CHECK (status <> 'superseded' OR valid_until IS NOT NULL),
  CONSTRAINT leela_supplier_products_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  CONSTRAINT leela_supplier_products_product_fk FOREIGN KEY (product_id) REFERENCES leela_products (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_supplier_products_variant_fk FOREIGN KEY (variant_id) REFERENCES leela_product_variants (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_supplier_products_supplier_fk FOREIGN KEY (supplier_id) REFERENCES leela_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_supplier_products_superseded_by_fk FOREIGN KEY (superseded_by_id) REFERENCES leela_supplier_products (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_supplier_products_preferred_uq (preferred_key),
  UNIQUE KEY leela_supplier_products_client_request_uq (client_request_id),
  KEY leela_supplier_products_scope_idx (supplier_id, product_id, variant_id, valid_from),
  KEY leela_supplier_products_product_idx (product_id, variant_id, status),
  KEY leela_supplier_products_ref_idx (supplier_product_ref),
  KEY leela_supplier_products_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TRIGGER leela_supplier_products_guard_insert BEFORE INSERT ON leela_supplier_products FOR EACH ROW
BEGIN
  IF NEW.superseded_by_id = NEW.id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_supplier_products_superseded_self_ck';
  END IF;
  IF NEW.status <> 'inactive' AND NEW.deleted_at IS NULL AND EXISTS (
    SELECT 1 FROM leela_supplier_products o
    WHERE o.supplier_id = NEW.supplier_id AND o.product_id = NEW.product_id
      AND IFNULL(o.variant_id, '') = IFNULL(NEW.variant_id, '')
      AND o.id <> NEW.id AND o.status <> 'inactive' AND o.deleted_at IS NULL
      AND o.valid_from <= IFNULL(NEW.valid_until, '9999-12-31')
      AND IFNULL(o.valid_until, '9999-12-31') >= NEW.valid_from
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_supplier_products_no_overlap';
  END IF;
END;

CREATE TRIGGER leela_supplier_products_guard_update BEFORE UPDATE ON leela_supplier_products FOR EACH ROW
BEGIN
  IF NEW.superseded_by_id = NEW.id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_supplier_products_superseded_self_ck';
  END IF;
  IF NEW.status <> 'inactive' AND NEW.deleted_at IS NULL AND EXISTS (
    SELECT 1 FROM leela_supplier_products o
    WHERE o.supplier_id = NEW.supplier_id AND o.product_id = NEW.product_id
      AND IFNULL(o.variant_id, '') = IFNULL(NEW.variant_id, '')
      AND o.id <> NEW.id AND o.status <> 'inactive' AND o.deleted_at IS NULL
      AND o.valid_from <= IFNULL(NEW.valid_until, '9999-12-31')
      AND IFNULL(o.valid_until, '9999-12-31') >= NEW.valid_from
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_supplier_products_no_overlap';
  END IF;
END;

ALTER TABLE leela_articles ADD CONSTRAINT leela_articles_supplier_fk FOREIGN KEY (supplier_id) REFERENCES leela_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE leela_article_cost_estimates ADD CONSTRAINT leela_article_cost_estimates_supplier_fk FOREIGN KEY (supplier_id) REFERENCES leela_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE leela_article_receipts ADD CONSTRAINT leela_article_receipts_supplier_fk FOREIGN KEY (supplier_id) REFERENCES leela_suppliers (id) ON DELETE RESTRICT ON UPDATE RESTRICT;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(
            'ALTER TABLE leela_articles DROP FOREIGN KEY leela_articles_supplier_fk;'
            .'ALTER TABLE leela_article_cost_estimates DROP FOREIGN KEY leela_article_cost_estimates_supplier_fk;'
            .'ALTER TABLE leela_article_receipts DROP FOREIGN KEY leela_article_receipts_supplier_fk;'
            .'DROP TABLE IF EXISTS leela_supplier_products; DROP TABLE IF EXISTS leela_suppliers;'
        );
    }
};
