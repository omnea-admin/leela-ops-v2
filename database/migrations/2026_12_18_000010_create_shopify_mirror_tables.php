<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4a: the Shopify mirror. MySQL 8.0.16+ form of leela-ops shopify_orders, shopify_draft_orders,
 * shopify_webhook_events and shopify_outbox, without the shop column (one store).
 *
 *  - leela_orders / leela_order_lines: Shopify orders as last fetched from the Admin API. Lines are a real table
 *    (the Node app kept them only in raw JSON) because invoices and GST need them. A row is written only from an
 *    object fetched from Shopify, never from a webhook payload, and only when it is at least as new as the stored
 *    row (shopify_updated_at). A deleted (tombstoned) row comes back only on a strictly newer fetch.
 *  - leela_draft_orders: Shopify draft orders, same rules. order_id is filled once the draft's order is mirrored.
 *  - leela_shopify_webhook_events: the inbox. One row per X-Shopify-Webhook-Id, processed at most once
 *    (the payload is only a trigger to re-fetch).
 *  - leela_shopify_outbox: every write from Leela to Shopify. At most one unresolved row per (kind, target)
 *    (virtual active_key + unique index). Every update raises version by exactly 1, and finished rows
 *    (succeeded, failed, cancelled) are frozen (trigger). Rows are never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_orders (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  shopify_gid varchar(255) CHARACTER SET ascii NOT NULL,
  name varchar(64) NOT NULL COMMENT 'the order name, e.g. #1234',
  order_number int NULL,
  customer_id char(36) CHARACTER SET ascii NULL COMMENT 'the leela customer with this Shopify id, when known',
  customer_shopify_gid varchar(255) CHARACTER SET ascii NULL,
  placed_at datetime(3) NOT NULL COMMENT 'Shopify createdAt',
  processed_at datetime(3) NULL,
  cancelled_at datetime(3) NULL,
  cancel_reason varchar(64) NULL,
  closed_at datetime(3) NULL,
  currency char(3) CHARACTER SET ascii NOT NULL,
  subtotal_price decimal(12,2) NULL,
  total_discounts decimal(12,2) NULL,
  total_shipping decimal(12,2) NULL,
  total_tax decimal(12,2) NULL,
  total_price decimal(12,2) NOT NULL,
  current_total_price decimal(12,2) NOT NULL COMMENT 'after edits and refunds',
  taxes_included tinyint(1) NULL,
  financial_status varchar(40) CHARACTER SET ascii NULL,
  fulfillment_status varchar(40) CHARACTER SET ascii NULL,
  place_of_supply varchar(100) NULL,
  source_name varchar(100) NULL COMMENT 'Shopify sales channel (web, pos, shopify_draft_order, ...)',
  tags json NOT NULL DEFAULT (JSON_ARRAY()),
  shipping_address json NULL,
  billing_address json NULL,
  shopify_updated_at datetime(3) NULL,
  deleted_at datetime(3) NULL,
  raw json NULL,
  synced_at datetime(3) NOT NULL,
  sync_source enum('webhook','reconcile','live','import') NOT NULL,
  CONSTRAINT leela_orders_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_orders_gid_check CHECK (REGEXP_LIKE(shopify_gid, '^gid://shopify/Order/[1-9][0-9]*$', 'c')),
  CONSTRAINT leela_orders_customer_gid_check CHECK (customer_shopify_gid IS NULL OR REGEXP_LIKE(customer_shopify_gid, '^gid://shopify/Customer/[1-9][0-9]*$', 'c')),
  CONSTRAINT leela_orders_money_check CHECK (total_price >= 0 AND current_total_price >= 0),
  CONSTRAINT leela_orders_tags_check CHECK (JSON_TYPE(tags) = 'ARRAY'),
  CONSTRAINT leela_orders_customer_fk FOREIGN KEY (customer_id) REFERENCES leela_customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_orders_gid_uq (shopify_gid),
  UNIQUE KEY leela_orders_name_uq (name),
  KEY leela_orders_customer_idx (customer_id, placed_at),
  KEY leela_orders_customer_gid_idx (customer_shopify_gid),
  KEY leela_orders_placed_idx (placed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_order_lines (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  order_id char(36) CHARACTER SET ascii NOT NULL,
  shopify_gid varchar(255) CHARACTER SET ascii NOT NULL,
  position int NOT NULL COMMENT '0-based, in Shopify order',
  variant_id char(36) CHARACTER SET ascii NULL COMMENT 'the leela variant with this Shopify id, when known',
  variant_shopify_gid varchar(255) CHARACTER SET ascii NULL,
  product_shopify_gid varchar(255) CHARACTER SET ascii NULL,
  title varchar(255) NOT NULL,
  variant_title varchar(255) NULL,
  sku varchar(120) NULL,
  quantity int NOT NULL COMMENT 'as ordered',
  current_quantity int NOT NULL COMMENT 'after edits and removals',
  unit_price decimal(12,2) NOT NULL COMMENT 'original unit price',
  discounted_unit_price decimal(12,2) NULL,
  total_discount decimal(12,2) NOT NULL DEFAULT 0,
  taxable tinyint(1) NULL,
  tax_lines json NOT NULL DEFAULT (JSON_ARRAY()) COMMENT '[{title, rate, amount}]',
  CONSTRAINT leela_order_lines_quantity_check CHECK (quantity >= 0 AND current_quantity >= 0),
  CONSTRAINT leela_order_lines_money_check CHECK (unit_price >= 0 AND total_discount >= 0),
  CONSTRAINT leela_order_lines_tax_check CHECK (JSON_TYPE(tax_lines) = 'ARRAY'),
  CONSTRAINT leela_order_lines_order_fk FOREIGN KEY (order_id) REFERENCES leela_orders (id) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT leela_order_lines_variant_fk FOREIGN KEY (variant_id) REFERENCES leela_product_variants (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_order_lines_gid_uq (shopify_gid),
  UNIQUE KEY leela_order_lines_position_uq (order_id, position),
  KEY leela_order_lines_variant_idx (variant_id),
  KEY leela_order_lines_variant_gid_idx (variant_shopify_gid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_draft_orders (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  shopify_gid varchar(255) CHARACTER SET ascii NOT NULL,
  name varchar(64) NOT NULL COMMENT 'e.g. #D12',
  status varchar(40) CHARACTER SET ascii NULL,
  customer_id char(36) CHARACTER SET ascii NULL,
  customer_shopify_gid varchar(255) CHARACTER SET ascii NULL,
  order_id char(36) CHARACTER SET ascii NULL COMMENT 'filled once the order is mirrored',
  order_shopify_gid varchar(255) CHARACTER SET ascii NULL,
  total_price decimal(12,2) NULL,
  created_on_shopify_at datetime(3) NOT NULL,
  completed_at datetime(3) NULL,
  shopify_updated_at datetime(3) NULL,
  deleted_at datetime(3) NULL,
  raw json NULL,
  synced_at datetime(3) NOT NULL,
  sync_source enum('webhook','reconcile','live','import') NOT NULL,
  CONSTRAINT leela_draft_orders_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_draft_orders_gid_check CHECK (REGEXP_LIKE(shopify_gid, '^gid://shopify/DraftOrder/[1-9][0-9]*$', 'c')),
  CONSTRAINT leela_draft_orders_order_gid_check CHECK (order_shopify_gid IS NULL OR REGEXP_LIKE(order_shopify_gid, '^gid://shopify/Order/[1-9][0-9]*$', 'c')),
  CONSTRAINT leela_draft_orders_customer_fk FOREIGN KEY (customer_id) REFERENCES leela_customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_draft_orders_order_fk FOREIGN KEY (order_id) REFERENCES leela_orders (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_draft_orders_gid_uq (shopify_gid),
  UNIQUE KEY leela_draft_orders_name_uq (name),
  KEY leela_draft_orders_order_gid_idx (order_shopify_gid),
  KEY leela_draft_orders_customer_idx (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_shopify_webhook_events (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  webhook_id varchar(255) CHARACTER SET ascii NOT NULL COMMENT 'X-Shopify-Webhook-Id',
  event_id varchar(255) CHARACTER SET ascii NULL COMMENT 'X-Shopify-Event-Id',
  topic varchar(100) CHARACTER SET ascii NOT NULL,
  api_version varchar(20) CHARACTER SET ascii NULL,
  resource_gid varchar(255) CHARACTER SET ascii NULL COMMENT 'the object to re-fetch',
  triggered_at datetime(3) NULL,
  payload json NOT NULL,
  received_at datetime(3) NOT NULL,
  status enum('received','processed','failed','ignored') NOT NULL DEFAULT 'received',
  attempts int NOT NULL DEFAULT 0,
  processed_at datetime(3) NULL,
  last_error text NULL,
  CONSTRAINT leela_shopify_webhook_events_attempts_check CHECK (attempts >= 0),
  UNIQUE KEY leela_shopify_webhook_events_webhook_uq (webhook_id),
  KEY leela_shopify_webhook_events_pending_idx (status, received_at),
  KEY leela_shopify_webhook_events_resource_idx (resource_gid, triggered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_shopify_outbox (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  kind varchar(100) CHARACTER SET ascii NOT NULL COMMENT 'what the write does, e.g. draft_order.create',
  target_gid varchar(255) CHARACTER SET ascii NOT NULL COMMENT 'the Shopify object written to',
  payload json NOT NULL,
  idempotency_key varchar(191) CHARACTER SET ascii NOT NULL,
  expected_state json NULL,
  observed_state json NULL,
  status enum('pending','in_flight','succeeded','failed_retryable','failed','needs_review','cancelled') NOT NULL DEFAULT 'pending',
  attempts int NOT NULL DEFAULT 0,
  version int NOT NULL DEFAULT 1,
  leased_by varchar(191) NULL,
  lease_until datetime(3) NULL,
  remote_sent_at datetime(3) NULL COMMENT 'committed just before the Shopify call: set = the write may have happened',
  next_attempt_at datetime(3) NOT NULL,
  last_error text NULL,
  result json NULL,
  resolved_by varchar(191) NULL,
  resolved_at datetime(3) NULL,
  resolution text NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  active_key varchar(400) CHARACTER SET ascii AS (IF(status IN ('pending','in_flight','failed_retryable','needs_review'), CONCAT(kind, '|', target_gid), NULL)) VIRTUAL,
  CONSTRAINT leela_shopify_outbox_kind_check CHECK (REGEXP_LIKE(kind, '^[a-z][a-z0-9_.]*$', 'c')),
  CONSTRAINT leela_shopify_outbox_target_check CHECK (REGEXP_LIKE(target_gid, '^gid://shopify/[A-Za-z]+/[1-9][0-9]*$', 'c')),
  CONSTRAINT leela_shopify_outbox_key_check CHECK (TRIM(idempotency_key) <> ''),
  CONSTRAINT leela_shopify_outbox_counts_check CHECK (attempts >= 0 AND version >= 1),
  CONSTRAINT leela_shopify_outbox_lease_check CHECK (status <> 'in_flight' OR (leased_by IS NOT NULL AND lease_until IS NOT NULL)),
  CONSTRAINT leela_shopify_outbox_resolved_check CHECK ((resolved_at IS NULL) = (resolved_by IS NULL)),
  UNIQUE KEY leela_shopify_outbox_idempotency_uq (idempotency_key),
  UNIQUE KEY leela_shopify_outbox_active_uq (active_key),
  KEY leela_shopify_outbox_due_idx (status, next_attempt_at),
  KEY leela_shopify_outbox_target_idx (target_gid, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TRIGGER leela_shopify_outbox_no_delete BEFORE DELETE ON leela_shopify_outbox FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'shopify outbox rows are never deleted';
END;

CREATE TRIGGER leela_shopify_outbox_guard BEFORE UPDATE ON leela_shopify_outbox FOR EACH ROW
BEGIN
  IF OLD.status IN ('succeeded','failed','cancelled') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a finished shopify outbox row cannot change';
  END IF;
  IF NOT (NEW.version = OLD.version + 1) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'shopify outbox updates must raise version by exactly 1';
  END IF;
  IF NOT (NEW.id <=> OLD.id AND NEW.kind <=> OLD.kind AND NEW.target_gid <=> OLD.target_gid AND NEW.idempotency_key <=> OLD.idempotency_key
      AND CAST(NEW.payload AS CHAR) <=> CAST(OLD.payload AS CHAR) AND NEW.created_at <=> OLD.created_at AND NEW.created_by <=> OLD.created_by) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'the operation of a shopify outbox row cannot change';
  END IF;
END;
SQL);
    }
};
