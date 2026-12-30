<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Blessing strips (the QR code on the back of the paper strip in every agarbatti pouch) and the points they earn.
 *
 *  - leela_blessing_batches: one print run. Codes work only while the batch is active, so a printed sheet that is
 *    lost or misprinted can be switched off.
 *  - leela_blessing_strips: one row per printed strip. `id` is the GUID and is never printed; `code` is the 8
 *    characters in the QR link. A strip belongs to the first member who claims it, for good (trigger).
 *  - leela_blessing_members: a person whose mobile number omnea-api verified by OTP (`user_id`).
 *  - leela_blessing_sessions: tokens of the blessings page, stored as SHA-256 only. They open nothing else.
 *  - leela_blessing_gifts: one row per member and level, written when the level is reached.
 *
 * Points are not stored: they are the number of strips the member holds.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leela_blessing_batches (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  name varchar(120) NOT NULL,
  status enum('draft','active','retired') NOT NULL DEFAULT 'draft',
  created_at datetime(3) NOT NULL,
  created_by varchar(191) NOT NULL,
  updated_at datetime(3) NOT NULL,
  updated_by varchar(191) NOT NULL,
  version int NOT NULL DEFAULT 1,
  CONSTRAINT leela_blessing_batches_name_check CHECK (TRIM(name) <> ''),
  CONSTRAINT leela_blessing_batches_version_check CHECK (version >= 1),
  UNIQUE KEY leela_blessing_batches_name_uq (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_blessing_members (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  user_id varchar(64) CHARACTER SET ascii NOT NULL COMMENT 'omnea-api user',
  phone varchar(20) CHARACTER SET ascii NOT NULL COMMENT 'verified by omnea-api, E.164',
  wrong_codes int NOT NULL DEFAULT 0 COMMENT 'unknown codes tried on wrong_on',
  wrong_on date NULL,
  created_at datetime(3) NOT NULL,
  updated_at datetime(3) NOT NULL,
  CONSTRAINT leela_blessing_members_phone_check CHECK (REGEXP_LIKE(phone, '^\\+[1-9][0-9]{7,14}$', 'c')),
  CONSTRAINT leela_blessing_members_wrong_check CHECK (wrong_codes >= 0),
  UNIQUE KEY leela_blessing_members_user_uq (user_id),
  KEY leela_blessing_members_phone_idx (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_blessing_sessions (
  token_hash char(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  member_id char(36) CHARACTER SET ascii NOT NULL,
  created_at datetime(3) NOT NULL,
  expires_at datetime(3) NOT NULL,
  CONSTRAINT leela_blessing_sessions_member_fk FOREIGN KEY (member_id) REFERENCES leela_blessing_members (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  KEY leela_blessing_sessions_expires_idx (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_blessing_strips (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY COMMENT 'the GUID, never printed',
  code char(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'printed in the QR link',
  batch_id char(36) CHARACTER SET ascii NOT NULL,
  sheet int NOT NULL,
  position int NOT NULL COMMENT 'place on the back of the sheet',
  member_id char(36) CHARACTER SET ascii NULL,
  claimed_at datetime(3) NULL,
  CONSTRAINT leela_blessing_strips_code_check CHECK (REGEXP_LIKE(code, '^[BCDFGHJKMNPQRTVWXY346789]{8}$', 'c')),
  CONSTRAINT leela_blessing_strips_place_check CHECK (sheet >= 1 AND position >= 1),
  CONSTRAINT leela_blessing_strips_claim_check CHECK ((member_id IS NULL) = (claimed_at IS NULL)),
  CONSTRAINT leela_blessing_strips_batch_fk FOREIGN KEY (batch_id) REFERENCES leela_blessing_batches (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT leela_blessing_strips_member_fk FOREIGN KEY (member_id) REFERENCES leela_blessing_members (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_blessing_strips_code_uq (code),
  UNIQUE KEY leela_blessing_strips_place_uq (batch_id, sheet, position),
  KEY leela_blessing_strips_member_idx (member_id, claimed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE leela_blessing_gifts (
  id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  member_id char(36) CHARACTER SET ascii NOT NULL,
  level enum('spark','glow','flame','radiance') NOT NULL,
  reached_at datetime(3) NOT NULL,
  given_at datetime(3) NULL,
  given_by varchar(191) NULL,
  CONSTRAINT leela_blessing_gifts_given_check CHECK ((given_at IS NULL) = (given_by IS NULL)),
  CONSTRAINT leela_blessing_gifts_member_fk FOREIGN KEY (member_id) REFERENCES leela_blessing_members (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  UNIQUE KEY leela_blessing_gifts_level_uq (member_id, level),
  KEY leela_blessing_gifts_open_idx (given_at, reached_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TRIGGER leela_blessing_strips_guard BEFORE UPDATE ON leela_blessing_strips FOR EACH ROW
BEGIN
  IF OLD.member_id IS NOT NULL AND NOT (NEW.member_id <=> OLD.member_id AND NEW.claimed_at <=> OLD.claimed_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a claimed blessing stays with its first owner';
  END IF;
  IF NOT (NEW.id <=> OLD.id AND NEW.code <=> OLD.code AND NEW.batch_id <=> OLD.batch_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a printed blessing keeps its id, code and batch';
  END IF;
END;

CREATE TRIGGER leela_blessing_strips_no_delete BEFORE DELETE ON leela_blessing_strips FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'printed blessings are never deleted (retire the batch)';
END;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS leela_blessing_gifts;
DROP TABLE IF EXISTS leela_blessing_strips;
DROP TABLE IF EXISTS leela_blessing_sessions;
DROP TABLE IF EXISTS leela_blessing_members;
DROP TABLE IF EXISTS leela_blessing_batches;
SQL);
    }
};
