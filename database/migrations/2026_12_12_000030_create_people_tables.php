<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2c: Inventory & stock, People (customers and service providers).
 *
 * Suppliers are the third kind of person. They already exist (ported and tested in omnea/leela-modules) and move
 * into this package by their own reviewed change, which also adds the foreign keys that point at them
 * (leela_articles.supplier_id and the supplier columns of the cost evidence).
 *
 *  - `leela_customers` replaces the `shopify_customers` mirror. The old `customer_ops_profiles` (visit order,
 *    payment-collection weekdays, ops notes) are columns of the customer, because the customer is native now.
 *    `peru` (the name locals know the customer by) and `nagar` (the area) are kept: delivery routes use them.
 *  - `leela_service_providers` is new: the people who perform pujas, rituals and astro consultancy. Their share
 *    of what the customer pays is set per booking (phase 4), so there is no default share here.
 *  - `leela_customer_types` is the closed list the discount rules and channel terms point at.
 *  - `user_id` links a customer or provider to their omnea-api user (OTP login); there is no staff table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_customer_types (
  code varchar(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  label varchar(100) NOT NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  CONSTRAINT leela_customer_types_code_check CHECK (REGEXP_LIKE(code, '^[a-z][a-z0-9_]*$', 'c')),
  UNIQUE KEY leela_customer_types_label_uq (label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO leela_customer_types (code, label) VALUES
  ('consumer', 'Consumer'),
  ('supermarket', 'Supermarket'),
  ('kiranam', 'Kiranam'),
  ('retail_chain', 'Retail Chain'),
  ('pooja_store', 'Pooja Store'),
  ('art_store', 'Art Store'),
  ('online_platform', 'Online Platform');

CREATE TABLE leela_customers (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  customer_type varchar(40) CHARACTER SET ascii NOT NULL DEFAULT 'consumer',
  display_name varchar(200) NOT NULL,
  first_name varchar(120) NULL,
  last_name varchar(120) NULL,
  email varchar(200) NULL,
  phone varchar(40) NULL,
  alt_phone varchar(40) NULL,
  gstin char(15) NULL,
  peru varchar(200) NULL COMMENT 'the name the customer is known by locally',
  nagar varchar(200) NULL COMMENT 'area or locality, used for delivery routes',
  geolocation_url varchar(500) NULL,
  address json NULL,
  tags json NOT NULL DEFAULT (JSON_ARRAY()),
  visit_order int NULL,
  collection_weekdays json NOT NULL DEFAULT (JSON_ARRAY()) COMMENT 'payment collection days, 0 = Sunday to 6 = Saturday',
  ops_notes text NULL,
  user_id varchar(64) CHARACTER SET ascii NULL COMMENT 'omnea-api user, for app login',
  status enum('active','inactive') NOT NULL DEFAULT 'active',
  shopify_gid varchar(255) CHARACTER SET ascii NULL COMMENT 'import and sync key, NULL for customers created here',
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  user_key varchar(64) CHARACTER SET ascii AS (IF(deleted_at IS NULL, user_id, NULL)) VIRTUAL,
  CONSTRAINT leela_customers_name_check CHECK (TRIM(display_name) <> ''),
  CONSTRAINT leela_customers_gstin_ck CHECK (gstin IS NULL OR REGEXP_LIKE(gstin, '^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$', 'c')),
  CONSTRAINT leela_customers_visit_order_check CHECK (visit_order IS NULL OR visit_order >= 0),
  CONSTRAINT leela_customers_weekdays_check CHECK (JSON_TYPE(collection_weekdays) = 'ARRAY' AND JSON_LENGTH(collection_weekdays) <= 7),
  CONSTRAINT leela_customers_tags_check CHECK (JSON_TYPE(tags) = 'ARRAY'),
  CONSTRAINT leela_customers_version_check CHECK (version >= 1),
  CONSTRAINT leela_customers_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  CONSTRAINT leela_customers_type_fk FOREIGN KEY (customer_type) REFERENCES leela_customer_types (code) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_customers_user_uq (user_key),
  UNIQUE KEY leela_customers_shopify_gid_uq (shopify_gid),
  UNIQUE KEY leela_customers_client_request_uq (client_request_id),
  KEY leela_customers_phone_idx (phone),
  KEY leela_customers_nagar_idx (nagar, visit_order),
  KEY leela_customers_type_idx (customer_type),
  KEY leela_customers_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_service_providers (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  name varchar(200) NOT NULL,
  specialities json NOT NULL DEFAULT (JSON_ARRAY()) COMMENT 'any of puja, ritual, astro',
  phone varchar(40) NULL,
  email varchar(200) NULL,
  city varchar(120) NULL,
  user_id varchar(64) CHARACTER SET ascii NULL COMMENT 'omnea-api user, for app login',
  status enum('active','inactive') NOT NULL DEFAULT 'active',
  notes text NULL,
  client_request_id varchar(128) CHARACTER SET ascii NULL,
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  deleted_at datetime(3) NULL,
  user_key varchar(64) CHARACTER SET ascii AS (IF(deleted_at IS NULL, user_id, NULL)) VIRTUAL,
  CONSTRAINT leela_service_providers_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_service_providers_specialities_check CHECK (JSON_TYPE(specialities) = 'ARRAY'),
  CONSTRAINT leela_service_providers_version_check CHECK (version >= 1),
  CONSTRAINT leela_service_providers_client_request_id_check CHECK (client_request_id IS NULL OR REGEXP_LIKE(client_request_id, '^[A-Za-z0-9:_-]{8,128}$')),
  UNIQUE KEY leela_service_providers_user_uq (user_key),
  UNIQUE KEY leela_service_providers_client_request_uq (client_request_id),
  KEY leela_service_providers_updated_idx (updated_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS leela_service_providers;
DROP TABLE IF EXISTS leela_customers;
DROP TABLE IF EXISTS leela_customer_types;
SQL);
    }
};
