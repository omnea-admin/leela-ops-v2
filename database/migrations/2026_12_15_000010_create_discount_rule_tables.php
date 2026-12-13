<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Discount rules (the policy and the log of what was applied). MySQL 8.0.16+ form of leela-ops
 * prisma/migrations/20261003090000_discount_rules, without the Shopify migration machinery (shadow samples, legacy
 * metaobject ids).
 *
 *  - leela_discount_rules: the policy. The columns hold every legacy field; only percentage and fixed discounts are
 *    evaluated (price_override, free_quantity, tags, roles and stop_processing are stored and shown, never applied).
 *  - leela_discount_rule_targets: the variants a rule is limited to (rules target variants only, as in the Node app).
 *  - leela_discount_rule_applications: append-only log of which rule produced which discount on which draft or order.
 *    Only order_ref may be filled, once.
 *
 * A handle is unique among live rules (virtual handle_key). A rule that has applications is never deleted
 * (FK RESTRICT, and the service deactivates it instead).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_discount_rules (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  handle varchar(120) NOT NULL,
  name varchar(200) NOT NULL,
  scope enum('order','product') NOT NULL,
  campaign varchar(200) NULL COMMENT 'a non-blank campaign makes it an event rule',
  priority int NOT NULL DEFAULT 100,
  active tinyint(1) NOT NULL DEFAULT 1,
  starts_at datetime(3) NULL,
  ends_at datetime(3) NULL,
  customer_type varchar(40) CHARACTER SET ascii NULL,
  customer_tag varchar(120) NULL,
  product_tag varchar(120) NULL,
  min_qty int NULL,
  min_amount decimal(12,2) NULL,
  place_of_supply json NOT NULL DEFAULT (JSON_ARRAY()),
  pin_codes json NOT NULL DEFAULT (JSON_ARRAY()),
  allowed_roles json NOT NULL DEFAULT (JSON_ARRAY()),
  action_type enum('percentage_discount','fixed_discount','price_override','free_quantity') NOT NULL,
  action_value decimal(12,4) NOT NULL,
  stop_processing tinyint(1) NOT NULL DEFAULT 0,
  notes text NULL,
  rule_updated_at datetime(3) NOT NULL COMMENT 'business last-updated instant, the priority tie-break',
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  handle_key varchar(120) AS (IF(deleted_at IS NULL, LOWER(handle), NULL)) VIRTUAL,
  CONSTRAINT leela_discount_rules_handle_check CHECK (TRIM(handle) <> '' AND handle = TRIM(handle)),
  CONSTRAINT leela_discount_rules_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_discount_rules_min_qty_check CHECK (min_qty IS NULL OR min_qty >= 0),
  CONSTRAINT leela_discount_rules_min_amount_check CHECK (min_amount IS NULL OR min_amount >= 0),
  CONSTRAINT leela_discount_rules_action_value_check CHECK (action_value >= 0),
  CONSTRAINT leela_discount_rules_percentage_check CHECK (action_type <> 'percentage_discount' OR action_value <= 100),
  CONSTRAINT leela_discount_rules_window_check CHECK (ends_at IS NULL OR starts_at IS NULL OR ends_at >= starts_at),
  CONSTRAINT leela_discount_rules_lists_check CHECK (JSON_TYPE(place_of_supply) = 'ARRAY' AND JSON_TYPE(pin_codes) = 'ARRAY' AND JSON_TYPE(allowed_roles) = 'ARRAY'),
  CONSTRAINT leela_discount_rules_version_check CHECK (version >= 1),
  CONSTRAINT leela_discount_rules_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  CONSTRAINT leela_discount_rules_type_fk FOREIGN KEY (customer_type) REFERENCES leela_customer_types (code) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_discount_rules_handle_uq (handle_key),
  UNIQUE KEY leela_discount_rules_client_request_uq (client_request_id),
  KEY leela_discount_rules_eval_idx (active, priority, rule_updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_discount_rule_targets (
  rule_id char(36) CHARACTER SET ascii NOT NULL,
  variant_id char(36) CHARACTER SET ascii NOT NULL,
  PRIMARY KEY (rule_id, variant_id),
  CONSTRAINT leela_discount_rule_targets_rule_fk FOREIGN KEY (rule_id) REFERENCES leela_discount_rules (id) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT leela_discount_rule_targets_variant_fk FOREIGN KEY (variant_id) REFERENCES leela_product_variants (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  KEY leela_discount_rule_targets_variant_idx (variant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_discount_rule_applications (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  rule_id char(36) CHARACTER SET ascii NOT NULL,
  rule_version int NOT NULL,
  source_ref varchar(64) NOT NULL COMMENT 'the draft order or order the discount was applied to',
  order_ref varchar(64) NULL COMMENT 'filled once, when a draft became an order',
  customer_id char(36) CHARACTER SET ascii NULL,
  applied_at datetime(3) NOT NULL,
  applied_by varchar(191) NOT NULL,
  rule_snapshot json NOT NULL,
  applied_discount json NOT NULL,
  cart_signature char(64) CHARACTER SET ascii NOT NULL,
  estimated_discount decimal(12,2) NULL,
  CONSTRAINT leela_discount_rule_applications_version_check CHECK (rule_version >= 1),
  CONSTRAINT leela_discount_rule_applications_source_check CHECK (TRIM(source_ref) <> ''),
  CONSTRAINT leela_discount_rule_applications_signature_check CHECK (REGEXP_LIKE(cart_signature, '^[0-9a-f]{64}$', 'c')),
  CONSTRAINT leela_discount_rule_applications_estimate_check CHECK (estimated_discount IS NULL OR estimated_discount >= 0),
  CONSTRAINT leela_discount_rule_applications_snapshot_check CHECK (JSON_TYPE(rule_snapshot) = 'OBJECT' AND JSON_TYPE(applied_discount) = 'OBJECT'),
  CONSTRAINT leela_discount_rule_applications_rule_fk FOREIGN KEY (rule_id) REFERENCES leela_discount_rules (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_discount_rule_applications_customer_fk FOREIGN KEY (customer_id) REFERENCES leela_customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_discount_rule_applications_source_rule_uq (source_ref, rule_id),
  KEY leela_discount_rule_applications_rule_idx (rule_id, applied_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TRIGGER leela_discount_rule_applications_no_delete BEFORE DELETE ON leela_discount_rule_applications FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'discount rule applications are never deleted';
END;

CREATE TRIGGER leela_discount_rule_applications_guard BEFORE UPDATE ON leela_discount_rule_applications FOR EACH ROW
BEGIN
  IF NOT (NEW.id <=> OLD.id AND NEW.rule_id <=> OLD.rule_id AND NEW.rule_version <=> OLD.rule_version AND NEW.source_ref <=> OLD.source_ref
      AND NEW.customer_id <=> OLD.customer_id AND NEW.applied_at <=> OLD.applied_at AND NEW.applied_by <=> OLD.applied_by
      AND NEW.cart_signature <=> OLD.cart_signature AND NEW.estimated_discount <=> OLD.estimated_discount
      AND CAST(NEW.rule_snapshot AS CHAR) <=> CAST(OLD.rule_snapshot AS CHAR) AND CAST(NEW.applied_discount AS CHAR) <=> CAST(OLD.applied_discount AS CHAR))
     OR (OLD.order_ref IS NOT NULL AND NOT (NEW.order_ref <=> OLD.order_ref)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'discount rule applications are immutable (only order_ref may be filled once)';
  END IF;
END;
SQL);
    }
};
