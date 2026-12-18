<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Receivables and inward payments. MySQL 8.0.16+ form of leela-ops
 * prisma/migrations/20261001090000_receivables, without the Shopify cutover machinery (persistence flags, ledger
 * mirror mode, metafield projection, shadow run).
 *
 *  - leela_order_receivables: one per order. order_total is a snapshot of the order total, given by the caller and
 *    refreshed as an audited event. amount_received / last_payment_at are maintained by the payments triggers and
 *    refused from anyone else; due_amount and payment_status are generated columns.
 *  - leela_inward_payments: append-only ledger. Never deleted; amount, mode, receivable, order and number never
 *    change; a voided row is frozen; a correction of amount or mode is void + repost (reverses_payment_id).
 *    payment_number is unique per receivable; client_request_id makes a post idempotent; a live UPI / bank
 *    transfer / cheque reference (UTR) is unique per mode (virtual utr_key).
 *  - leela_customer_receivable_summary: view replacing the customer total_amount_due / last_payment_date fields.
 *
 * A receivable names its order by order_id = leela_orders.id (Phase 4a; orders made in Leela have no Shopify id) and
 * keeps order_name as a snapshot. The foreign keys to leela_orders are added by whichever of this change and
 * Phase 4a merges second.
 * collected_by and every *_by column hold the omnea-api user id (no staff table).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_order_receivables (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  order_id char(36) CHARACTER SET ascii NOT NULL COMMENT 'leela_orders.id',
  order_name varchar(64) NOT NULL COMMENT 'snapshot of the order name (#1234)',
  customer_id char(36) CHARACTER SET ascii NULL,
  currency char(3) CHARACTER SET ascii NOT NULL DEFAULT 'INR',
  order_total decimal(12,2) NOT NULL,
  order_total_source varchar(64) NOT NULL DEFAULT 'order_total',
  order_total_refreshed_at datetime(3) NOT NULL,
  order_created_at datetime(3) NULL,
  amount_received decimal(12,2) NOT NULL DEFAULT 0 COMMENT 'maintained by the inward payments triggers',
  due_amount decimal(12,2) AS (GREATEST(order_total - amount_received, 0)) STORED,
  payment_status varchar(8) CHARACTER SET ascii AS (CASE WHEN amount_received >= order_total THEN 'paid' WHEN amount_received > 0 THEN 'partial' ELSE 'pending' END) STORED,
  status_override enum('refunded','written_off','disputed','not_tracked') NULL,
  last_payment_at datetime(3) NULL COMMENT 'maintained by the inward payments triggers',
  legacy_snapshot json NULL COMMENT 'legacy payment fields at import (reconciliation only, never an input)',
  notes text NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  CONSTRAINT leela_order_receivables_order_name_check CHECK (TRIM(order_name) <> ''),
  CONSTRAINT leela_order_receivables_currency_check CHECK (REGEXP_LIKE(currency, '^[A-Z]{3}$', 'c')),
  CONSTRAINT leela_order_receivables_total_check CHECK (order_total >= 0),
  CONSTRAINT leela_order_receivables_received_check CHECK (amount_received >= 0),
  CONSTRAINT leela_order_receivables_version_check CHECK (version >= 1),
  CONSTRAINT leela_order_receivables_customer_fk FOREIGN KEY (customer_id) REFERENCES leela_customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_order_receivables_order_uq (order_id),
  KEY leela_order_receivables_customer_idx (customer_id),
  KEY leela_order_receivables_name_idx (order_name),
  KEY leela_order_receivables_open_idx (payment_status, last_payment_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_inward_payments (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  receivable_id char(36) CHARACTER SET ascii NOT NULL,
  order_id char(36) CHARACTER SET ascii NOT NULL,
  payment_number int NOT NULL,
  received_at datetime(3) NOT NULL,
  amount decimal(12,2) NOT NULL,
  payment_mode enum('cash','upi','bank_transfer','card','cheque','other') NOT NULL,
  reference_utr varchar(128) NULL,
  collected_by varchar(191) NULL COMMENT 'omnea-api user id of who collected the money',
  notes text NULL,
  due_after_snapshot decimal(12,2) NULL COMMENT 'informational: due after this payment, computed at post time',
  client_request_id char(36) CHARACTER SET ascii NULL COMMENT 'idempotency key from the form',
  voided_at datetime(3) NULL,
  voided_by varchar(191) NULL,
  void_reason varchar(500) NULL,
  reverses_payment_id char(36) CHARACTER SET ascii NULL COMMENT 'the voided payment this correction replaces',
  legacy_ref varchar(128) CHARACTER SET ascii NULL COMMENT 'import key of the legacy payment record',
  legacy_customer_name varchar(200) NULL,
  legacy_phone varchar(32) NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  utr_key varchar(160) AS (IF(voided_at IS NULL AND reference_utr IS NOT NULL AND reference_utr <> '' AND payment_mode IN ('upi','bank_transfer','cheque'),
                              CONCAT(payment_mode, ':', reference_utr), NULL)) VIRTUAL,
  CONSTRAINT leela_inward_payments_number_check CHECK (payment_number > 0),
  CONSTRAINT leela_inward_payments_amount_check CHECK (amount > 0 OR (voided_at IS NOT NULL AND void_reason = 'legacy_non_positive')),
  CONSTRAINT leela_inward_payments_void_check CHECK ((voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL)),
  CONSTRAINT leela_inward_payments_void_reason_check CHECK (void_reason IS NULL OR TRIM(void_reason) <> ''),
  CONSTRAINT leela_inward_payments_reverses_self_check CHECK (reverses_payment_id IS NULL OR reverses_payment_id <> id),
  CONSTRAINT leela_inward_payments_version_check CHECK (version >= 1),
  CONSTRAINT leela_inward_payments_receivable_fk FOREIGN KEY (receivable_id) REFERENCES leela_order_receivables (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_inward_payments_reverses_fk FOREIGN KEY (reverses_payment_id) REFERENCES leela_inward_payments (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_inward_payments_number_uq (receivable_id, payment_number),
  UNIQUE KEY leela_inward_payments_client_request_uq (client_request_id),
  UNIQUE KEY leela_inward_payments_utr_uq (utr_key),
  UNIQUE KEY leela_inward_payments_legacy_uq (legacy_ref),
  KEY leela_inward_payments_order_idx (order_id),
  KEY leela_inward_payments_list_idx (received_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TRIGGER leela_inward_payments_totals_insert AFTER INSERT ON leela_inward_payments FOR EACH ROW
BEGIN
  SET @leela_receivable_totals = 1;
  UPDATE leela_order_receivables r SET
    amount_received = COALESCE((SELECT SUM(p.amount) FROM leela_inward_payments p WHERE p.receivable_id = NEW.receivable_id AND p.voided_at IS NULL), 0),
    last_payment_at = (SELECT MAX(p.received_at) FROM leela_inward_payments p WHERE p.receivable_id = NEW.receivable_id AND p.voided_at IS NULL)
  WHERE r.id = NEW.receivable_id;
END;

CREATE TRIGGER leela_inward_payments_totals_update AFTER UPDATE ON leela_inward_payments FOR EACH ROW
BEGIN
  IF NOT (NEW.amount <=> OLD.amount AND NEW.voided_at <=> OLD.voided_at AND NEW.received_at <=> OLD.received_at) THEN
    SET @leela_receivable_totals = 1;
    UPDATE leela_order_receivables r SET
      amount_received = COALESCE((SELECT SUM(p.amount) FROM leela_inward_payments p WHERE p.receivable_id = NEW.receivable_id AND p.voided_at IS NULL), 0),
      last_payment_at = (SELECT MAX(p.received_at) FROM leela_inward_payments p WHERE p.receivable_id = NEW.receivable_id AND p.voided_at IS NULL)
    WHERE r.id = NEW.receivable_id;
  END IF;
END;

CREATE TRIGGER leela_inward_payments_guard BEFORE UPDATE ON leela_inward_payments FOR EACH ROW
BEGIN
  IF OLD.voided_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a voided payment is immutable';
  END IF;
  IF NOT (NEW.id <=> OLD.id AND NEW.amount <=> OLD.amount AND NEW.receivable_id <=> OLD.receivable_id AND NEW.payment_number <=> OLD.payment_number
      AND NEW.payment_mode <=> OLD.payment_mode AND NEW.order_id <=> OLD.order_id AND NEW.client_request_id <=> OLD.client_request_id
      AND NEW.created_at <=> OLD.created_at AND NEW.created_by <=> OLD.created_by AND NEW.reverses_payment_id <=> OLD.reverses_payment_id
      AND NEW.legacy_ref <=> OLD.legacy_ref) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'payment amount, mode, receivable, order and number are immutable; void and repost';
  END IF;
END;

CREATE TRIGGER leela_inward_payments_no_delete BEFORE DELETE ON leela_inward_payments FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'inward payments are never deleted (void them)';
END;

CREATE TRIGGER leela_order_receivables_no_delete BEFORE DELETE ON leela_order_receivables FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order receivables are never deleted';
END;

CREATE TRIGGER leela_order_receivables_totals_insert BEFORE INSERT ON leela_order_receivables FOR EACH ROW
BEGIN
  IF NEW.amount_received <> 0 OR NEW.last_payment_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'amount_received / last_payment_at are maintained from inward payments';
  END IF;
END;

CREATE TRIGGER leela_order_receivables_totals_update BEFORE UPDATE ON leela_order_receivables FOR EACH ROW
BEGIN
  -- The payments triggers set the flag for exactly one row update; it is consumed here so it cannot leak.
  IF @leela_receivable_totals = 1 THEN
    SET @leela_receivable_totals = NULL;
  ELSEIF NOT (NEW.amount_received <=> OLD.amount_received AND NEW.last_payment_at <=> OLD.last_payment_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'amount_received / last_payment_at are maintained from inward payments';
  END IF;
  IF NOT (NEW.id <=> OLD.id AND NEW.order_id <=> OLD.order_id AND NEW.created_at <=> OLD.created_at AND NEW.created_by <=> OLD.created_by) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a receivable keeps its order and creation details';
  END IF;
END;

CREATE VIEW leela_customer_receivable_summary AS
SELECT customer_id,
       SUM(due_amount) AS total_amount_due,
       MAX(last_payment_at) AS last_payment_at,
       SUM(due_amount > 0) AS open_orders
FROM leela_order_receivables
WHERE customer_id IS NOT NULL AND (status_override IS NULL OR status_override <> 'not_tracked')
GROUP BY customer_id;
SQL);
    }
};
