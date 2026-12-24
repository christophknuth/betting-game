-- 0010: draws and quotes fetched from the lottery company (B-32)
--
-- `draw_import` carries the rule that each draw is asked about once: the row is
-- written before the request, and its key refuses a second one. `draw_quote`
-- holds what came back until an administrator confirms it.
--
-- Neither is a read model. Nothing in the event store says what they contain,
-- so a rebuild must not touch them, and they refer to a draw by its date - the
-- quotes may be there before the draw is.
--
-- Idempotent: both carry IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS draw_import (
    kind ENUM('numbers', 'quotes') NOT NULL,
    draw_date DATE NOT NULL,
    outcome ENUM('asked', 'imported', 'failed') NOT NULL COMMENT 'asked: the run died before it had an answer',
    failure TEXT NULL COMMENT 'Why nothing came of it',
    asked_at DATETIME(6) NOT NULL,
    PRIMARY KEY (kind, draw_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS draw_quote (
    draw_date DATE PRIMARY KEY,
    amounts JSON NOT NULL COMMENT 'Winning class -> what one row was paid',
    fetched_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
