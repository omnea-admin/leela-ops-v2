<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * GST period lock and invoice-line snapshots. MySQL 8.0.16+ form of leela-ops
 * prisma/migrations/20261007090000_gst_periods.
 *
 * An open period is computed live from the orders (GstCalculator). Locking a period freezes the result of that same
 * computation here; a locked period is rendered only from this snapshot. Unlocking archives the whole snapshot in
 * audit_log and opens the period again. filed / amended stay reserved (no flow uses them yet).
 *
 * What the database enforces:
 *  - lock details are all-or-nothing per status; a locked snapshot's lock details and totals never change, and
 *    filed / amended periods cannot be reopened or deleted; a period's identity never changes;
 *  - a line is written only while its period is open (inside the lock transaction), is never updated, and is
 *    deleted only once its period is open again (after an unlock);
 *  - a period can move to locked only when its lines match its totals (count and every money sum). PostgreSQL
 *    checked this in a deferred constraint trigger at COMMIT; MySQL has none, so the check runs in the BEFORE
 *    UPDATE trigger of the status change, and the service writes the lines first.
 *
 * Lines name their order and order line by leela_orders.id / leela_order_lines.id (not Shopify GIDs: orders made in
 * Leela have none). The foreign keys to leela_orders are added by whichever of this change and Phase 4a merges second;
 * there is none to the customer, because a snapshot must survive later edits.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_gst_periods (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  period char(7) CHARACTER SET ascii NOT NULL COMMENT 'YYYY-MM, the calendar month in Asia/Kolkata',
  status enum('open','locked','filed','amended') NOT NULL DEFAULT 'open',
  locked_at datetime(3) NULL,
  locked_by varchar(191) NULL,
  filed_at datetime(3) NULL,
  totals json NULL,
  notes text NULL,
  created_at datetime(3) NOT NULL,
  updated_at datetime(3) NOT NULL,
  CONSTRAINT leela_gst_periods_period_check CHECK (REGEXP_LIKE(period, '^[0-9]{4}-(0[1-9]|1[0-2])$', 'c')),
  CONSTRAINT leela_gst_periods_lock_fields_check CHECK (
    (status = 'open' AND locked_at IS NULL AND locked_by IS NULL AND totals IS NULL)
    OR (status <> 'open' AND locked_at IS NOT NULL AND locked_by IS NOT NULL AND TRIM(locked_by) <> '' AND totals IS NOT NULL AND JSON_TYPE(totals) = 'OBJECT')),
  CONSTRAINT leela_gst_periods_filed_check CHECK (filed_at IS NULL OR status IN ('filed','amended')),
  UNIQUE KEY leela_gst_periods_period_uq (period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_gst_invoice_lines (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  period_id char(36) CHARACTER SET ascii NOT NULL,
  line_position int NOT NULL COMMENT 'report order',
  order_id char(36) CHARACTER SET ascii NOT NULL COMMENT 'leela_orders.id',
  order_name varchar(64) NOT NULL,
  order_created_at datetime(3) NOT NULL,
  invoice_date date NOT NULL COMMENT 'Asia/Kolkata calendar day of order_created_at',
  line_id char(36) CHARACTER SET ascii NOT NULL COMMENT 'leela_order_lines.id',
  product_id varchar(64) CHARACTER SET ascii NULL COMMENT 'the product or variant id the line was sold as',
  product_title varchar(255) NULL,
  customer_id char(36) CHARACTER SET ascii NULL COMMENT 'leela_customers.id',
  customer_name varchar(255) NOT NULL,
  customer_gstin varchar(15) NULL,
  is_b2b tinyint(1) NOT NULL,
  hsn varchar(16) NULL,
  gst_rate decimal(5,2) NULL,
  gst_rate_raw varchar(32) NULL COMMENT 'the rate text exactly as read; gst_rate is its number',
  gst_treatment varchar(32) NULL,
  pos_code char(2) CHARACTER SET ascii NULL,
  pos_label varchar(80) NOT NULL,
  pos_source varchar(40) NOT NULL,
  taxes_included tinyint(1) NOT NULL,
  quantity decimal(12,3) NOT NULL,
  invoice_value decimal(16,3) NOT NULL COMMENT 'the order total',
  gross decimal(14,2) NOT NULL,
  taxable_value decimal(14,2) NOT NULL,
  igst decimal(14,2) NOT NULL DEFAULT 0,
  cgst decimal(14,2) NOT NULL DEFAULT 0,
  sgst decimal(14,2) NOT NULL DEFAULT 0,
  total_tax decimal(14,2) NOT NULL,
  formula_version varchar(32) NOT NULL,
  computed_at datetime(3) NOT NULL,
  CONSTRAINT leela_gst_invoice_lines_position_check CHECK (line_position >= 0),
  CONSTRAINT leela_gst_invoice_lines_pos_code_check CHECK (pos_code IS NULL OR REGEXP_LIKE(pos_code, '^[0-9]{2}$')),
  CONSTRAINT leela_gst_invoice_lines_formula_check CHECK (TRIM(formula_version) <> ''),
  CONSTRAINT leela_gst_invoice_lines_igst_xor_check CHECK (igst = 0 OR (cgst = 0 AND sgst = 0)),
  CONSTRAINT leela_gst_invoice_lines_total_tax_check CHECK (total_tax = igst + cgst + sgst),
  CONSTRAINT leela_gst_invoice_lines_b2b_check CHECK (is_b2b = (customer_gstin IS NOT NULL)),
  CONSTRAINT leela_gst_invoice_lines_period_fk FOREIGN KEY (period_id) REFERENCES leela_gst_periods (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_gst_invoice_lines_line_uq (period_id, line_id),
  UNIQUE KEY leela_gst_invoice_lines_position_uq (period_id, line_position),
  KEY leela_gst_invoice_lines_order_idx (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TRIGGER leela_gst_invoice_lines_insert BEFORE INSERT ON leela_gst_invoice_lines FOR EACH ROW
BEGIN
  DECLARE parent varchar(8);
  -- A locking read sees the latest committed status (and waits for a lock or unlock in progress).
  SELECT status INTO parent FROM leela_gst_periods WHERE id = NEW.period_id FOR SHARE;
  IF parent IS NOT NULL AND parent <> 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GST period is not open: snapshot lines are written only while it is being locked';
  END IF;
END;

CREATE TRIGGER leela_gst_invoice_lines_no_update BEFORE UPDATE ON leela_gst_invoice_lines FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GST invoice lines are a frozen snapshot and cannot be updated';
END;

CREATE TRIGGER leela_gst_invoice_lines_delete BEFORE DELETE ON leela_gst_invoice_lines FOR EACH ROW
BEGIN
  DECLARE parent varchar(8);
  SELECT status INTO parent FROM leela_gst_periods WHERE id = OLD.period_id FOR SHARE;
  IF parent IS NOT NULL AND parent <> 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GST period is locked: its snapshot lines cannot be deleted';
  END IF;
END;

CREATE TRIGGER leela_gst_periods_no_delete BEFORE DELETE ON leela_gst_periods FOR EACH ROW
BEGIN
  IF OLD.status <> 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a GST period that is not open cannot be deleted';
  END IF;
END;

CREATE TRIGGER leela_gst_periods_insert BEFORE INSERT ON leela_gst_periods FOR EACH ROW
BEGIN
  IF NEW.status <> 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a GST period starts open and is locked with its snapshot lines';
  END IF;
END;

CREATE TRIGGER leela_gst_periods_guard BEFORE UPDATE ON leela_gst_periods FOR EACH ROW
BEGIN
  DECLARE n int;
  DECLARE s_gross, s_taxable, s_igst, s_cgst, s_sgst decimal(20,2);
  IF NOT (NEW.id <=> OLD.id AND NEW.period <=> OLD.period AND NEW.created_at <=> OLD.created_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GST period identity is immutable';
  END IF;
  IF OLD.status <> 'open' AND NEW.status <> 'open'
     AND NOT (NEW.locked_at <=> OLD.locked_at AND NEW.locked_by <=> OLD.locked_by AND CAST(NEW.totals AS CHAR) <=> CAST(OLD.totals AS CHAR)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a locked GST period keeps its snapshot totals and lock details';
  END IF;
  IF OLD.status IN ('filed','amended') AND NEW.status = 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a filed or amended GST period cannot be reopened';
  END IF;
  IF OLD.status = 'open' AND NEW.status <> 'open' THEN
    IF NEW.status <> 'locked' THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'an open GST period can only be locked';
    END IF;
    SELECT COUNT(*), COALESCE(SUM(gross), 0), COALESCE(SUM(taxable_value), 0), COALESCE(SUM(igst), 0), COALESCE(SUM(cgst), 0), COALESCE(SUM(sgst), 0)
      INTO n, s_gross, s_taxable, s_igst, s_cgst, s_sgst
      FROM leela_gst_invoice_lines WHERE period_id = NEW.id;
    IF NOT (n <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(NEW.totals, '$.lineCount')) AS SIGNED)
        AND s_gross <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(NEW.totals, '$.overall.gross')) AS DECIMAL(20,2))
        AND s_taxable <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(NEW.totals, '$.overall.taxableValue')) AS DECIMAL(20,2))
        AND s_igst <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(NEW.totals, '$.overall.igst')) AS DECIMAL(20,2))
        AND s_cgst <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(NEW.totals, '$.overall.cgst')) AS DECIMAL(20,2))
        AND s_sgst <=> CAST(JSON_UNQUOTE(JSON_EXTRACT(NEW.totals, '$.overall.sgst')) AS DECIMAL(20,2))) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GST period snapshot lines do not match the stored totals';
    END IF;
  END IF;
END;
SQL);
    }
};
