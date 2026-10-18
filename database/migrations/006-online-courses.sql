-- 006 — online courses: student passwords, email verification, lessons
--
-- Carries a database at 005 up to the nineteen-table ledger.sql. Five new
-- tables, no existing table altered, nothing dropped — except, in section 0,
-- empty copies of these same five tables left behind by future.sql.
--
-- FRESH INSTALL: do not run this. Run ledger.sql, which already contains all of
-- it. Running both is an error — the CREATE TABLEs collide.
--
-- The table comments are NOT repeated here. They live in ledger.sql, which is
-- the description of the database; a migration is the diff that gets you there.
--
-- THE GRANT SECTION AT THE BOTTOM IS PART OF THE MIGRATION. Same trap as 004:
-- the application's SELECT and INSERT reach these tables because they were
-- granted on `mpc_db.*`, but every UPDATE and DELETE below was granted per
-- table, and a per-table GRANT cannot be made before the table exists. Skip it
-- and registration works, the verification link refuses with a privileges
-- error, and nobody can ever sign in. That reads as a bug in verify-email.php.
-- It is not; it is this file, half run.
--
-- Run it, as the OWNER account, with:
--     cd ~/repositories/mpc
--     mysql -u OWNER -p DBNAME < database/migrations/006-online-courses.sql


SET NAMES utf8mb4;
SET time_zone = '+00:00';


-- ---------------------------------------------------------------------------
-- 0. FIRST, CHECK WHETHER THESE TABLES ALREADY EXIST IN THE OLD SHAPE.
-- ---------------------------------------------------------------------------
--
-- The same situation 004 met, and it was true again on the machine this was
-- written on: running future.sql once leaves `modules`, `lessons`,
-- `lesson_progress`, `email_verifications` and `password_resets` in the shape
-- future.sql drew — `lessons` with no youtube_id, no is_published, no quiz_id.
-- Skipping section 1 because "the tables are already there" gives a lessons
-- screen that dies with `Unknown column 'youtube_id'` on its first save.
--
-- CHECK:
--
--     SELECT TABLE_NAME FROM information_schema.TABLES
--      WHERE TABLE_SCHEMA = DATABASE()
--        AND TABLE_NAME IN ('modules','lessons','lesson_progress',
--                           'email_verifications','password_resets','recordings');
--
-- Nothing listed: go straight to section 1.
--
-- Anything listed: future.sql made them and nothing has ever written to them —
-- no code touched them until this commit. Confirm they are empty (every count
-- must be 0), then drop them. `recordings` is in the list only because its
-- foreign key to the old `lessons` blocks the drop; it is a future.sql table
-- with no code behind it either.
--
--     SELECT (SELECT COUNT(*) FROM modules), (SELECT COUNT(*) FROM lessons),
--            (SELECT COUNT(*) FROM lesson_progress),
--            (SELECT COUNT(*) FROM email_verifications),
--            (SELECT COUNT(*) FROM password_resets),
--            (SELECT COUNT(*) FROM recordings);
--
--     DROP TABLE IF EXISTS recordings, lesson_progress, lessons, modules,
--                          password_resets, email_verifications;
--
-- Not done automatically. A DROP in a file people run without reading is how
-- a migration deletes the one table that did, after all, have rows in it.


-- ---------------------------------------------------------------------------
-- 1. The tables. Identical to ledger.sql; read the comments there.
-- ---------------------------------------------------------------------------

CREATE TABLE email_verifications (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64)        NOT NULL,
  expires_at DATETIME        NOT NULL,
  used_at    DATETIME        NULL,
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (id),
  UNIQUE KEY uq_verify_token (token_hash),
  KEY ix_verify_user (user_id, created_at),
  CONSTRAINT fk_verify_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_resets (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64)        NOT NULL,
  expires_at DATETIME        NOT NULL,
  used_at    DATETIME        NULL,
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (id),
  UNIQUE KEY uq_reset_token (token_hash),
  KEY ix_reset_user (user_id, created_at),
  CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE modules (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  course_id     BIGINT UNSIGNED NOT NULL,
  title         VARCHAR(160)    NOT NULL,
  summary       VARCHAR(400)    NULL,
  position      SMALLINT        NOT NULL DEFAULT 0,

  PRIMARY KEY (id),
  KEY ix_modules_course (course_id, position),
  CONSTRAINT fk_modules_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lessons (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  module_id        BIGINT UNSIGNED NOT NULL,
  title            VARCHAR(160)    NOT NULL,
  body             MEDIUMTEXT      NULL,
  youtube_id       CHAR(11)        NULL,
  duration_minutes SMALLINT UNSIGNED NULL,
  position         SMALLINT        NOT NULL DEFAULT 0,
  is_free_preview  TINYINT(1)      NOT NULL DEFAULT 0,
  is_published     TINYINT(1)      NOT NULL DEFAULT 0,
  quiz_id          BIGINT UNSIGNED NULL,
  created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (id),
  KEY ix_lessons_module (module_id, position),
  KEY ix_lessons_quiz (quiz_id),
  CONSTRAINT fk_lessons_module FOREIGN KEY (module_id) REFERENCES modules (id) ON DELETE CASCADE,
  CONSTRAINT fk_lessons_quiz   FOREIGN KEY (quiz_id)   REFERENCES quizzes (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lesson_progress (
  user_id      BIGINT UNSIGNED NOT NULL,
  lesson_id    BIGINT UNSIGNED NOT NULL,
  completed_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (user_id, lesson_id),
  KEY ix_progress_lesson (lesson_id),
  CONSTRAINT fk_prog_user   FOREIGN KEY (user_id)   REFERENCES users (id)   ON DELETE CASCADE,
  CONSTRAINT fk_prog_lesson FOREIGN KEY (lesson_id) REFERENCES lessons (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- 2. Grants. Run as the owner, with the user and database names edited.
-- ---------------------------------------------------------------------------
--
-- SELECT and INSERT already reach these tables through `mpc_db.*`. What
-- follows is only what goes beyond appending.
--
--   email_verifications, password_resets  UPDATE — a link is spent by setting
--       used_at. No DELETE: a spent link is the record that someone proved they
--       held that inbox, and when.
--   modules, lessons  UPDATE, DELETE — course material is a document, and gets
--       corrected and reorganised.
--   lesson_progress   DELETE — un-ticking a lesson. No UPDATE is needed; a row
--       is inserted when finished and deleted when not.
--
-- users needs nothing new. The application has held UPDATE on it since the
-- ledger shipped, and setting a password or email_verified_at is an UPDATE.

-- GRANT UPDATE         ON mpc_db.email_verifications TO 'mpc_app'@'localhost';
-- GRANT UPDATE         ON mpc_db.password_resets     TO 'mpc_app'@'localhost';
-- GRANT UPDATE, DELETE ON mpc_db.modules             TO 'mpc_app'@'localhost';
-- GRANT UPDATE, DELETE ON mpc_db.lessons             TO 'mpc_app'@'localhost';
-- GRANT DELETE         ON mpc_db.lesson_progress     TO 'mpc_app'@'localhost';
-- FLUSH PRIVILEGES;

-- Commented out on purpose, like 004 and 005: on cPanel the application user is
-- `cpaneluser_mpcapp`, not `mpc_app`, and the lines as written would grant to a
-- user that does not exist instead of failing. Uncomment, fix both names, run.
--
-- To check afterwards, as the application user:
--     SHOW GRANTS;
-- tests/bootstrap.php builds exactly these grants for the scratch database.
