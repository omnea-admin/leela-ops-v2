<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2a: Inventory & stock, Articles (things the business buys: raw items and packaging items).
 *
 * MySQL 8.0.16+ form of leela-ops prisma/migrations 20260929090000_packaging and the materials, estimates and
 * inbound-trip part of 20261008090000_costing. Design agreed for v2:
 *
 *  - one `leela_articles` master table (kind = raw | packaging) with a detail table per kind: the old
 *    `materials` (raw items, e.g. kumkuma by the kg) and `packaging_items` become detail rows;
 *  - the `shop` column and the Shopify GID / metaobject columns are gone: the database belongs to Leela only;
 *  - "unique among live rows" (PostgreSQL partial unique index) = a generated *_key column that is NULL for
 *    rows outside the rule, with a plain unique index on it;
 *  - cost evidence (estimates, inbound trips, receipt lines) stays append-only: rows are voided, never edited;
 *    the PostgreSQL trigger functions become MySQL triggers that refuse the write with SIGNAL;
 *  - product_id / variant_id / supplier_id are plain UUID columns here; their foreign keys are added by the
 *    migration that creates the referenced table (products in 2b, suppliers when they move from
 *    omnea/leela-modules), exactly as the old schema deferred packaging_items.supplier_id.
 *
 * Audit columns (created_by, updated_by, entered_by, voided_by) hold the actor string the services receive:
 * the id of the signed-in user from omnea-api. There are no staff tables; users and roles are omnea-api's.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_articles (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  kind enum('raw','packaging') NOT NULL,
  code varchar(120) NULL COMMENT 'internal / supplier SKU',
  name varchar(200) NOT NULL,
  unit varchar(24) NULL COMMENT 'unit the item is bought and counted in, e.g. kg, pcs',
  supplier_id char(36) CHARACTER SET ascii NULL COMMENT 'usual supplier, FK added when suppliers move to this package',
  hsn_code varchar(16) NULL,
  gst_percent decimal(5,2) NULL,
  image_path varchar(500) NULL,
  status enum('active','inactive','discontinued') NOT NULL DEFAULT 'active',
  notes text NULL,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  code_key varchar(120) AS (IF(deleted_at IS NULL, LOWER(code), NULL)) VIRTUAL,
  name_key varchar(260) AS (IF(deleted_at IS NULL, CONCAT(kind, '|', LOWER(REGEXP_REPLACE(TRIM(name), '[[:space:]]+', ' '))), NULL)) VIRTUAL,
  CONSTRAINT leela_articles_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_articles_code_check CHECK (code IS NULL OR TRIM(code) <> ''),
  CONSTRAINT leela_articles_gst_check CHECK (gst_percent IS NULL OR gst_percent BETWEEN 0 AND 100),
  CONSTRAINT leela_articles_version_check CHECK (version >= 1),
  CONSTRAINT leela_articles_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  UNIQUE KEY leela_articles_code_uq (code_key),
  UNIQUE KEY leela_articles_name_uq (name_key),
  UNIQUE KEY leela_articles_client_request_uq (client_request_id),
  KEY leela_articles_kind_idx (kind, status),
  KEY leela_articles_supplier_idx (supplier_id),
  KEY leela_articles_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Raw items (old `materials`): bought per kg, filled by ml or g.
CREATE TABLE leela_raw_articles (
  article_id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  fill_unit enum('ml','g') NOT NULL,
  density_kg_per_l decimal(8,4) NULL,
  fill_loss_pct decimal(5,2) NOT NULL DEFAULT 0,
  CONSTRAINT leela_raw_articles_article_fk FOREIGN KEY (article_id) REFERENCES leela_articles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_raw_articles_density_check CHECK (density_kg_per_l IS NULL OR (density_kg_per_l > 0 AND density_kg_per_l < 5)),
  CONSTRAINT leela_raw_articles_fill_loss_check CHECK (fill_loss_pct >= 0 AND fill_loss_pct < 50),
  CONSTRAINT leela_raw_articles_density_required_ck CHECK (fill_unit <> 'ml' OR density_kg_per_l IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Packaging items (old `packaging_items`). current_stock is a planning figure, never decremented
-- automatically (old design decision D20); the real stock ledger arrives with the inventory module.
CREATE TABLE leela_packaging_articles (
  article_id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  packaging_type varchar(120) NULL,
  material varchar(120) NULL,
  size_text varchar(120) NULL,
  purchase_cost decimal(12,4) NULL,
  moq int NULL,
  current_stock int NULL,
  reorder_level int NULL,
  lead_time_days int NULL,
  CONSTRAINT leela_packaging_articles_article_fk FOREIGN KEY (article_id) REFERENCES leela_articles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_packaging_articles_purchase_cost_check CHECK (purchase_cost >= 0),
  CONSTRAINT leela_packaging_articles_moq_check CHECK (moq >= 0),
  CONSTRAINT leela_packaging_articles_current_stock_check CHECK (current_stock >= 0),
  CONSTRAINT leela_packaging_articles_reorder_level_check CHECK (reorder_level >= 0),
  CONSTRAINT leela_packaging_articles_lead_time_days_check CHECK (lead_time_days >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- A packaging specification: the bill of packaging materials for one product or variant.
CREATE TABLE leela_packaging_specs (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  name varchar(200) NOT NULL,
  spec_code varchar(64) NULL,
  product_id char(36) CHARACTER SET ascii NULL COMMENT 'FK added with leela_products (phase 2b)',
  variant_id char(36) CHARACTER SET ascii NULL COMMENT 'FK added with leela_product_variants (phase 2b)',
  units_per_carton int NULL,
  loss_percent decimal(5,2) NULL,
  estimated_cost decimal(12,4) NULL,
  effective_from date NULL,
  version_label varchar(64) NULL COMMENT 'free-text revision label, not the edit counter',
  status enum('draft','active','inactive','superseded') NOT NULL DEFAULT 'draft',
  notes text NULL,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  code_key varchar(64) AS (IF(deleted_at IS NULL, LOWER(spec_code), NULL)) VIRTUAL,
  active_variant_key char(36) CHARACTER SET ascii AS (IF(status = 'active' AND deleted_at IS NULL AND variant_id IS NOT NULL, variant_id, NULL)) VIRTUAL,
  active_product_key char(36) CHARACTER SET ascii AS (IF(status = 'active' AND deleted_at IS NULL AND variant_id IS NULL AND product_id IS NOT NULL, product_id, NULL)) VIRTUAL,
  CONSTRAINT leela_packaging_specs_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_packaging_specs_code_check CHECK (spec_code IS NULL OR TRIM(spec_code) <> ''),
  CONSTRAINT leela_packaging_specs_units_per_carton_check CHECK (units_per_carton > 0),
  CONSTRAINT leela_packaging_specs_loss_percent_check CHECK (loss_percent BETWEEN 0 AND 100),
  CONSTRAINT leela_packaging_specs_estimated_cost_check CHECK (estimated_cost >= 0),
  CONSTRAINT leela_packaging_specs_version_check CHECK (version >= 1),
  CONSTRAINT leela_packaging_specs_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  UNIQUE KEY leela_packaging_specs_code_uq (code_key),
  UNIQUE KEY leela_packaging_specs_active_variant_uq (active_variant_key),
  UNIQUE KEY leela_packaging_specs_active_product_uq (active_product_key),
  UNIQUE KEY leela_packaging_specs_client_request_uq (client_request_id),
  KEY leela_packaging_specs_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_packaging_spec_components (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  spec_id char(36) CHARACTER SET ascii NOT NULL,
  role enum('primary_container','closure','front_label','back_label','carton','shrink_wrap','insert','other') NOT NULL,
  article_id char(36) CHARACTER SET ascii NOT NULL,
  qty decimal(12,3) NOT NULL,
  position int NOT NULL DEFAULT 0,
  slot_key varchar(40) AS (IF(role <> 'other', role, NULL)) VIRTUAL,
  CONSTRAINT leela_packaging_spec_components_qty_check CHECK (qty > 0),
  CONSTRAINT leela_packaging_spec_components_position_check CHECK (position >= 0),
  CONSTRAINT leela_packaging_spec_components_spec_fk FOREIGN KEY (spec_id) REFERENCES leela_packaging_specs (id) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT leela_packaging_spec_components_article_fk FOREIGN KEY (article_id) REFERENCES leela_articles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_packaging_spec_components_spec_role_article_key (spec_id, role, article_id),
  UNIQUE KEY leela_packaging_components_role_uq (spec_id, slot_key),
  KEY leela_packaging_components_article_idx (article_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_packaging_jobs (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  job_ref varchar(64) NOT NULL,
  spec_id char(36) CHARACTER SET ascii NULL,
  product_id char(36) CHARACTER SET ascii NULL COMMENT 'FK added with leela_products (phase 2b)',
  variant_id char(36) CHARACTER SET ascii NULL COMMENT 'FK added with leela_product_variants (phase 2b)',
  batch_ref varchar(64) NULL,
  job_date date NULL,
  planned_qty int NULL,
  completed_qty int NULL,
  rejected_qty int NULL,
  start_at datetime(3) NULL,
  end_at datetime(3) NULL,
  assigned_user_id varchar(191) NULL COMMENT 'omnea-api user id of the person doing the job',
  assigned_to_text varchar(200) NULL,
  location varchar(200) NULL,
  priority enum('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
  status enum('planned','ready','in_progress','on_hold','completed','cancelled') NOT NULL DEFAULT 'planned',
  actual_packaging_cost decimal(12,4) NULL,
  variance_cost decimal(12,4) NULL,
  notes text NULL,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  ref_key varchar(64) AS (IF(deleted_at IS NULL, LOWER(job_ref), NULL)) VIRTUAL,
  CONSTRAINT leela_packaging_jobs_job_ref_check CHECK (TRIM(job_ref) <> ''),
  CONSTRAINT leela_packaging_jobs_planned_qty_check CHECK (planned_qty >= 0),
  CONSTRAINT leela_packaging_jobs_completed_qty_check CHECK (completed_qty >= 0),
  CONSTRAINT leela_packaging_jobs_rejected_qty_check CHECK (rejected_qty >= 0),
  CONSTRAINT leela_packaging_jobs_actual_cost_check CHECK (actual_packaging_cost >= 0),
  CONSTRAINT leela_packaging_jobs_assigned_to_text_check CHECK (assigned_to_text IS NULL OR TRIM(assigned_to_text) <> ''),
  CONSTRAINT leela_packaging_jobs_time_ck CHECK (end_at IS NULL OR start_at IS NULL OR end_at >= start_at),
  CONSTRAINT leela_packaging_jobs_version_check CHECK (version >= 1),
  CONSTRAINT leela_packaging_jobs_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  CONSTRAINT leela_packaging_jobs_spec_fk FOREIGN KEY (spec_id) REFERENCES leela_packaging_specs (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_packaging_jobs_ref_uq (ref_key),
  UNIQUE KEY leela_packaging_jobs_client_request_uq (client_request_id),
  KEY leela_packaging_jobs_date_idx (job_date, status),
  KEY leela_packaging_jobs_spec_idx (spec_id),
  KEY leela_packaging_jobs_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ------------------------------------------------------------------ cost evidence (append-only)
-- A quote or estimate for a raw item. Never edited or deleted: a wrong row is voided once, with who and why.
CREATE TABLE leela_article_cost_estimates (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  article_id char(36) CHARACTER SET ascii NOT NULL,
  cost_per_kg decimal(14,4) NOT NULL,
  valid_from date NOT NULL,
  source enum('quote','estimate') NOT NULL,
  supplier_id char(36) CHARACTER SET ascii NULL,
  supplier_name varchar(200) NULL COMMENT 'name as it was when the quote was entered',
  reference varchar(200) NULL,
  note text NULL,
  entered_by varchar(191) NOT NULL,
  entered_at datetime(3) NOT NULL,
  voided_at datetime(3) NULL,
  voided_by varchar(191) NULL,
  void_reason varchar(500) NULL,
  CONSTRAINT leela_article_cost_estimates_cost_check CHECK (cost_per_kg >= 0),
  CONSTRAINT leela_article_cost_estimates_entered_by_check CHECK (TRIM(entered_by) <> ''),
  CONSTRAINT leela_article_cost_estimates_article_fk FOREIGN KEY (article_id) REFERENCES leela_articles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  KEY leela_article_cost_estimates_article_idx (article_id, valid_from, entered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_inbound_trips (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  trip_date date NOT NULL,
  transporter_name varchar(200) NULL,
  vehicle_ref varchar(64) NULL,
  trip_cost decimal(14,2) NOT NULL COMMENT 'whole trip charge ex recoverable GST, 0 when the supplier delivered free',
  note text NULL,
  entered_by varchar(191) NOT NULL,
  entered_at datetime(3) NOT NULL,
  voided_at datetime(3) NULL,
  voided_by varchar(191) NULL,
  void_reason varchar(500) NULL,
  CONSTRAINT leela_inbound_trips_cost_check CHECK (trip_cost >= 0),
  CONSTRAINT leela_inbound_trips_entered_by_check CHECK (TRIM(entered_by) <> ''),
  KEY leela_inbound_trips_date_idx (trip_date, entered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_article_receipts (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  trip_id char(36) CHARACTER SET ascii NOT NULL,
  line_no int NOT NULL,
  article_id char(36) CHARACTER SET ascii NOT NULL,
  supplier_id char(36) CHARACTER SET ascii NULL,
  supplier_name varchar(200) NULL,
  qty_kg decimal(14,3) NOT NULL,
  price_per_kg decimal(14,4) NOT NULL,
  invoice_no varchar(64) NULL,
  invoice_date date NULL,
  note text NULL,
  CONSTRAINT leela_article_receipts_line_no_check CHECK (line_no >= 1),
  CONSTRAINT leela_article_receipts_qty_check CHECK (qty_kg > 0),
  CONSTRAINT leela_article_receipts_price_check CHECK (price_per_kg >= 0),
  CONSTRAINT leela_article_receipts_trip_fk FOREIGN KEY (trip_id) REFERENCES leela_inbound_trips (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_article_receipts_article_fk FOREIGN KEY (article_id) REFERENCES leela_articles (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_article_receipts_trip_line_key (trip_id, line_no),
  KEY leela_article_receipts_article_idx (article_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Void-only: no DELETE; the only UPDATE allowed is a one-time void (voided_at, voided_by, void_reason).
CREATE TRIGGER leela_article_cost_estimates_no_delete BEFORE DELETE ON leela_article_cost_estimates FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_article_cost_estimates rows are append-only and cannot be deleted (void the row instead)';
END;

CREATE TRIGGER leela_article_cost_estimates_void_only BEFORE UPDATE ON leela_article_cost_estimates FOR EACH ROW
BEGIN
  IF OLD.voided_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_article_cost_estimates row is already voided and cannot change';
  END IF;
  IF NEW.voided_at IS NULL OR NEW.voided_by IS NULL OR TRIM(NEW.voided_by) = '' OR NEW.void_reason IS NULL OR TRIM(NEW.void_reason) = '' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_article_cost_estimates rows can only be voided (with who and why), never edited';
  END IF;
  IF NOT (NEW.id <=> OLD.id AND NEW.article_id <=> OLD.article_id AND NEW.cost_per_kg <=> OLD.cost_per_kg AND NEW.valid_from <=> OLD.valid_from
     AND NEW.source <=> OLD.source AND NEW.supplier_id <=> OLD.supplier_id AND NEW.supplier_name <=> OLD.supplier_name AND NEW.reference <=> OLD.reference
     AND NEW.note <=> OLD.note AND NEW.entered_by <=> OLD.entered_by AND NEW.entered_at <=> OLD.entered_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_article_cost_estimates rows are append-only: only the void fields may be set';
  END IF;
END;

CREATE TRIGGER leela_inbound_trips_no_delete BEFORE DELETE ON leela_inbound_trips FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_inbound_trips rows are append-only and cannot be deleted (void the row instead)';
END;

CREATE TRIGGER leela_inbound_trips_void_only BEFORE UPDATE ON leela_inbound_trips FOR EACH ROW
BEGIN
  IF OLD.voided_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_inbound_trips row is already voided and cannot change';
  END IF;
  IF NEW.voided_at IS NULL OR NEW.voided_by IS NULL OR TRIM(NEW.voided_by) = '' OR NEW.void_reason IS NULL OR TRIM(NEW.void_reason) = '' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_inbound_trips rows can only be voided (with who and why), never edited';
  END IF;
  IF NOT (NEW.id <=> OLD.id AND NEW.trip_date <=> OLD.trip_date AND NEW.transporter_name <=> OLD.transporter_name AND NEW.vehicle_ref <=> OLD.vehicle_ref
     AND NEW.trip_cost <=> OLD.trip_cost AND NEW.note <=> OLD.note AND NEW.entered_by <=> OLD.entered_by AND NEW.entered_at <=> OLD.entered_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_inbound_trips rows are append-only: only the void fields may be set';
  END IF;
END;

-- Receipt lines never change at all: they are voided through their trip.
CREATE TRIGGER leela_article_receipts_no_update BEFORE UPDATE ON leela_article_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_article_receipts rows are append-only (void the parent trip instead)';
END;

CREATE TRIGGER leela_article_receipts_no_delete BEFORE DELETE ON leela_article_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'leela_article_receipts rows are append-only (void the parent trip instead)';
END;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS leela_article_receipts;
DROP TABLE IF EXISTS leela_inbound_trips;
DROP TABLE IF EXISTS leela_article_cost_estimates;
DROP TABLE IF EXISTS leela_packaging_jobs;
DROP TABLE IF EXISTS leela_packaging_spec_components;
DROP TABLE IF EXISTS leela_packaging_specs;
DROP TABLE IF EXISTS leela_packaging_articles;
DROP TABLE IF EXISTS leela_raw_articles;
DROP TABLE IF EXISTS leela_articles;
SQL);
    }
};
