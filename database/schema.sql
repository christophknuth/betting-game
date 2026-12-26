-- MariaDB schema: lottery syndicate (Lotto 6 aus 49)
-- Version: 2.0 - base version
-- Engine: InnoDB for ACID compliance and foreign keys
--
-- Core idea: each participant has exactly one bet row per BET PERIOD. The unique key on
-- bet_row(participant_id, bet_period_id) enforces that structurally, not as a check in
-- code.
--
-- How long a period runs is up to the administrator: a single period spanning the whole
-- tipp year yields "one row per year", twelve monthly periods allow a monthly change.
-- Periods of one tipp year must not overlap - otherwise two rows of the same participant
-- would be valid on the same day.
--
-- The schema of the sports-betting extension lives in schema-e2-sports.sql.

-- Drop existing tables (in correct order due to foreign keys)
DROP TABLE IF EXISTS schema_migration;
DROP TABLE IF EXISTS notification;
DROP TABLE IF EXISTS participant_contact;
DROP TABLE IF EXISTS draw_quote;
DROP TABLE IF EXISTS draw_import;
DROP TABLE IF EXISTS command_log;
DROP TABLE IF EXISTS projection_state;
DROP TABLE IF EXISTS event_publisher;
DROP TABLE IF EXISTS snapshot;
DROP TABLE IF EXISTS event_stream;
DROP TABLE IF EXISTS event_store;
DROP TABLE IF EXISTS payout_share;
DROP TABLE IF EXISTS payout;
DROP TABLE IF EXISTS fee;
DROP TABLE IF EXISTS ticket_row_match;
DROP TABLE IF EXISTS ticket_draw_result;
DROP TABLE IF EXISTS draw;
DROP TABLE IF EXISTS ticket_row;
DROP TABLE IF EXISTS ticket;
DROP TABLE IF EXISTS bet_row;
DROP TABLE IF EXISTS bet_period;
DROP TABLE IF EXISTS membership;
DROP TABLE IF EXISTS tipp_year;
DROP TABLE IF EXISTS participant;
DROP TABLE IF EXISTS user;

-- ============================================================
-- Master data
-- ============================================================

CREATE TABLE user (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    email VARCHAR(100) NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_login DATETIME NULL,
    is_active BOOLEAN DEFAULT TRUE,
    UNIQUE KEY uk_username (username),
    UNIQUE KEY uk_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE participant (
    participant_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL COMMENT 'Optional - guest participants have no account',
    display_name VARCHAR(50) NOT NULL,
    -- E1-01: the Keycloak account this participant *is*, from the token's `sub`.
    -- Set by a self-registration and the reason it needs no manual attribute in
    -- the realm: the API recognises the same person by it on every request.
    -- NULL where the administrator entered somebody who has no account yet.
    keycloak_subject VARCHAR(64) NULL COMMENT 'Keycloak `sub` of the account that registered',
    registered_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    -- pending: registered themselves, waiting for the administrator (E1-01)
    -- active:  plays. The only state that may join a tipp year (B-11)
    -- inactive: a refused registration, or somebody who left (B-25)
    status ENUM('pending', 'active', 'inactive') NOT NULL DEFAULT 'active',
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (user_id) REFERENCES user(user_id) ON DELETE SET NULL,
    UNIQUE KEY uk_user (user_id),
    -- One participant per account. Without it a second registration from the
    -- same login would create a second participant, and identity would resolve
    -- to whichever the query happened to find first.
    UNIQUE KEY uk_keycloak_subject (keycloak_subject),
    INDEX idx_display_name (display_name),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Tipp year and membership
-- ============================================================

CREATE TABLE tipp_year (
    tipp_year_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    start_date DATE NOT NULL COMMENT 'Freely defined, not tied to the calendar',
    end_date DATE NOT NULL,
    status ENUM('planned', 'running', 'closed', 'distributed') DEFAULT 'planned',
    ticket_cost_per_row DECIMAL(10, 2) NOT NULL COMMENT 'Cost of one row per draw',
    -- The lottery company charges a Bearbeitungsentgelt per Spielauftrag on top
    -- of the rows, and the rate depends on how long the order runs. Both rates
    -- are agreed for the season, which is why they live on the tipp year; the
    -- ticket records which of them it was actually charged.
    processing_fee_single_week DECIMAL(10, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Fee for a Spielauftrag covering at most one week',
    processing_fee_multi_week DECIMAL(10, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Fee for a Spielauftrag running longer than one week',
    successor_id INT NULL COMMENT 'The tipp year that starts when this one is over',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    -- 1 while the year is running, NULL otherwise. Equal NULLs do not collide
    -- in a unique key, equal ones do - so the key below carries the rule "at
    -- most one running tipp year" without constraining the other states.
    running_marker TINYINT GENERATED ALWAYS AS (IF(status = 'running', 1, NULL)) STORED,
    UNIQUE KEY uk_single_running_year (running_marker)
        COMMENT 'Enforces: at most one tipp year is running at a time',
    UNIQUE KEY uk_successor (successor_id)
        COMMENT 'Enforces: a tipp year follows at most one other',
    CONSTRAINT fk_tipp_year_successor
        FOREIGN KEY (successor_id) REFERENCES tipp_year(tipp_year_id) ON DELETE SET NULL,
    INDEX idx_status (status),
    INDEX idx_period (start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE membership (
    membership_id INT AUTO_INCREMENT PRIMARY KEY,
    participant_id INT NOT NULL,
    tipp_year_id INT NOT NULL,
    joined_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    left_at DATETIME NULL,
    status ENUM('active', 'ended') DEFAULT 'active',
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (participant_id) REFERENCES participant(participant_id) ON DELETE CASCADE,
    FOREIGN KEY (tipp_year_id) REFERENCES tipp_year(tipp_year_id) ON DELETE CASCADE,
    UNIQUE KEY uk_participant_year (participant_id, tipp_year_id),
    INDEX idx_tipp_year (tipp_year_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Bet period: the freely chosen validity window of a bet row
-- ============================================================

CREATE TABLE bet_period (
    bet_period_id INT AUTO_INCREMENT PRIMARY KEY,
    tipp_year_id INT NOT NULL,
    name VARCHAR(100) NOT NULL COMMENT 'e.g. "2026 full year", "Q1 2026", "March 2026"',
    start_date DATE NOT NULL COMMENT 'Freely chosen by the administrator',
    end_date DATE NOT NULL,
    sequence INT NOT NULL DEFAULT 1 COMMENT 'Order within the tipp year',
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (tipp_year_id) REFERENCES tipp_year(tipp_year_id) ON DELETE CASCADE,
    UNIQUE KEY uk_year_start (tipp_year_id, start_date),
    INDEX idx_tipp_year (tipp_year_id),
    INDEX idx_range (start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Bet row: one per participant and bet period
-- ============================================================

CREATE TABLE bet_row (
    bet_row_id INT AUTO_INCREMENT PRIMARY KEY,
    participant_id INT NOT NULL,
    bet_period_id INT NOT NULL,
    numbers JSON NOT NULL COMMENT 'Six distinct numbers 1-49, sorted ascending',
    assigned_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (participant_id) REFERENCES participant(participant_id) ON DELETE CASCADE,
    FOREIGN KEY (bet_period_id) REFERENCES bet_period(bet_period_id) ON DELETE CASCADE,
    UNIQUE KEY uk_participant_period (participant_id, bet_period_id)
        COMMENT 'Enforces: one row per participant per period',
    INDEX idx_bet_period (bet_period_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- The monthly ticket
-- ============================================================

CREATE TABLE ticket (
    ticket_id INT AUTO_INCREMENT PRIMARY KEY,
    tipp_year_id INT NOT NULL,
    period_start DATE NOT NULL COMMENT 'The day the Spielauftrag was handed in',
    -- Not entered by hand: what is chosen at the counter is a Laufzeit in weeks
    -- and the draw days. period_end is period_start plus duration_weeks weeks
    -- less a day, and draw_count follows from the weeks and the days chosen -
    -- 6 aus 49 is drawn every Wednesday and Saturday, holidays included. Both
    -- are stored rather than derived on read: what a submitted ticket covered
    -- and cost must not move when a rule changes.
    period_end DATE NOT NULL,
    -- NULL only for tickets handed in before the Laufzeit was recorded; their
    -- period and draw count still say what they played.
    duration_weeks TINYINT UNSIGNED NULL COMMENT 'Laufzeit in weeks, as chosen at submission',
    draw_days ENUM('wednesday', 'saturday', 'both') NULL
        COMMENT 'Which of the two weekly draws the ticket takes part in',
    lottery_reference VARCHAR(100) NULL COMMENT 'Receipt id from the lottery operator',
    superzahl TINYINT NULL COMMENT '0-9, from the ticket serial - applies to every row',
    row_count INT NOT NULL DEFAULT 0,
    draw_count INT NOT NULL DEFAULT 0 COMMENT 'duration_weeks * draw days per week',
    processing_fee DECIMAL(10, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Bearbeitungsentgelt charged for this Spielauftrag, as a snapshot',
    total_cost DECIMAL(10, 2) NOT NULL DEFAULT 0.00
        COMMENT 'row_count * draw_count * ticket_cost_per_row + processing_fee',
    status ENUM('draft', 'submitted', 'settled') DEFAULT 'draft',
    submitted_at DATETIME NULL,
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (tipp_year_id) REFERENCES tipp_year(tipp_year_id) ON DELETE CASCADE,
    UNIQUE KEY uk_year_period (tipp_year_id, period_start),
    INDEX idx_period (period_start, period_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ticket_row (
    ticket_row_id INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT NOT NULL,
    bet_row_id INT NOT NULL,
    numbers JSON NOT NULL COMMENT 'Snapshot at submission - a later correction does not change it',
    FOREIGN KEY (ticket_id) REFERENCES ticket(ticket_id) ON DELETE CASCADE,
    FOREIGN KEY (bet_row_id) REFERENCES bet_row(bet_row_id) ON DELETE CASCADE,
    UNIQUE KEY uk_ticket_bet_row (ticket_id, bet_row_id),
    INDEX idx_bet_row (bet_row_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Draws and winnings
-- ============================================================

CREATE TABLE draw (
    draw_id INT AUTO_INCREMENT PRIMARY KEY,
    tipp_year_id INT NOT NULL,
    draw_date DATE NOT NULL,
    numbers JSON NULL COMMENT 'The six drawn numbers, sorted ascending',
    superzahl TINYINT NULL COMMENT '0-9',
    status ENUM('scheduled', 'drawn', 'evaluated') DEFAULT 'scheduled',
    recorded_at DATETIME NULL,
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (tipp_year_id) REFERENCES tipp_year(tipp_year_id) ON DELETE CASCADE,
    UNIQUE KEY uk_draw_date (draw_date),
    INDEX idx_tipp_year (tipp_year_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ticket_draw_result (
    ticket_draw_result_id INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT NOT NULL,
    draw_id INT NOT NULL,
    total_amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00 COMMENT 'What the whole ticket won',
    winning_classes JSON NULL COMMENT 'Class -> row count and amount',
    recorded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (ticket_id) REFERENCES ticket(ticket_id) ON DELETE CASCADE,
    FOREIGN KEY (draw_id) REFERENCES draw(draw_id) ON DELETE CASCADE,
    -- One result per draw, not one per ticket and draw. A draw is played by
    -- exactly one ticket, so recording the winnings again corrects that one
    -- figure. Keyed on the pair it did not: as soon as the covering ticket was
    -- a different one than the first time, the correction became a second row,
    -- the draw appeared twice in the list, and both amounts were summed into
    -- the year's total.
    UNIQUE KEY uk_draw (draw_id),
    INDEX idx_ticket (ticket_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ticket_row_match (
    ticket_row_match_id INT AUTO_INCREMENT PRIMARY KEY,
    ticket_row_id INT NOT NULL,
    draw_id INT NOT NULL,
    matched_numbers TINYINT NOT NULL COMMENT '0-6',
    superzahl_matched BOOLEAN NOT NULL DEFAULT FALSE,
    winning_class TINYINT NULL COMMENT '1-9, null when nothing was won',
    amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    calculated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (ticket_row_id) REFERENCES ticket_row(ticket_row_id) ON DELETE CASCADE,
    FOREIGN KEY (draw_id) REFERENCES draw(draw_id) ON DELETE CASCADE,
    UNIQUE KEY uk_row_draw (ticket_row_id, draw_id),
    INDEX idx_draw (draw_id),
    INDEX idx_winning_class (winning_class)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Gebuehren
-- ============================================================

CREATE TABLE fee (
    fee_id INT AUTO_INCREMENT PRIMARY KEY,
    participant_id INT NOT NULL,
    ticket_id INT NOT NULL,
    amount DECIMAL(10, 2) NOT NULL COMMENT 'Ticket cost divided by the participants on it',
    paid_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00
        COMMENT 'What has come in for it - not always the amount, see B-31',
    due_date DATE NOT NULL,
    payment_status ENUM('open', 'paid', 'waived', 'offset') DEFAULT 'open'
        COMMENT 'offset: taken off the share of the yearly distribution',
    paid_at DATETIME NULL,
    payment_method VARCHAR(50) NULL,
    booked_by VARCHAR(100) NULL COMMENT 'Admin who recorded the payment',
    note VARCHAR(255) NULL,
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (participant_id) REFERENCES participant(participant_id) ON DELETE CASCADE,
    FOREIGN KEY (ticket_id) REFERENCES ticket(ticket_id) ON DELETE CASCADE,
    UNIQUE KEY uk_participant_ticket (participant_id, ticket_id),
    INDEX idx_ticket (ticket_id),
    INDEX idx_payment_status (payment_status),
    INDEX idx_due_date (due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Jahresausschuettung
-- ============================================================

CREATE TABLE payout (
    payout_id INT AUTO_INCREMENT PRIMARY KEY,
    tipp_year_id INT NOT NULL,
    total_winnings DECIMAL(12, 2) NOT NULL,
    participant_count INT NOT NULL,
    share_per_participant DECIMAL(12, 2) NOT NULL,
    distributed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    booked_by VARCHAR(100) NULL,
    note VARCHAR(255) NULL,
    version INT DEFAULT 0 COMMENT 'Optimistic locking',
    FOREIGN KEY (tipp_year_id) REFERENCES tipp_year(tipp_year_id) ON DELETE CASCADE,
    UNIQUE KEY uk_tipp_year (tipp_year_id) COMMENT 'One distribution per year'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payout_share (
    payout_share_id INT AUTO_INCREMENT PRIMARY KEY,
    payout_id INT NOT NULL,
    participant_id INT NOT NULL,
    gross_amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Share of the winnings before open fees were taken off',
    outstanding_fees DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Fees of the year still open when it was booked',
    credited_fees DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Fees of the year that were paid too much',
    amount DECIMAL(12, 2) NOT NULL
        COMMENT 'What is paid out: gross plus credit less open fees, never below zero',
    payment_status ENUM('open', 'paid') DEFAULT 'open',
    paid_at DATETIME NULL,
    FOREIGN KEY (payout_id) REFERENCES payout(payout_id) ON DELETE CASCADE,
    FOREIGN KEY (participant_id) REFERENCES participant(participant_id) ON DELETE CASCADE,
    UNIQUE KEY uk_payout_participant (payout_id, participant_id),
    INDEX idx_participant (participant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Event Sourcing
-- ============================================================

CREATE TABLE event_store (
    event_store_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    aggregate_type VARCHAR(50) NOT NULL COMMENT 'tipp_year, bet_period, bet_row, ticket, draw, participant',
    aggregate_id VARCHAR(100) NOT NULL,
    version BIGINT NOT NULL,
    event_type VARCHAR(100) NOT NULL COMMENT 'bet_row.assigned, draw.recorded, etc.',
    event_data JSON NOT NULL,
    metadata JSON NULL,
    occurred_at DATETIME(6) NOT NULL COMMENT 'Microsecond precision',
    causation_id VARCHAR(36) NULL COMMENT 'Command ID that caused this event',
    correlation_id VARCHAR(36) NULL COMMENT 'Trace ID for distributed tracing',
    UNIQUE KEY uk_aggregate_version (aggregate_type, aggregate_id, version),
    INDEX idx_aggregate (aggregate_type, aggregate_id),
    INDEX idx_event_type (event_type),
    INDEX idx_occurred_at (occurred_at),
    INDEX idx_correlation_id (correlation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE event_stream (
    stream_id VARCHAR(100) PRIMARY KEY COMMENT 'aggregateType-aggregateId',
    aggregate_type VARCHAR(50) NOT NULL,
    aggregate_id VARCHAR(100) NOT NULL,
    current_version BIGINT NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_aggregate (aggregate_type, aggregate_id),
    INDEX idx_aggregate_type (aggregate_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE snapshot (
    snapshot_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    stream_id VARCHAR(100) NOT NULL,
    version BIGINT NOT NULL,
    aggregate_state JSON NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (stream_id) REFERENCES event_stream(stream_id) ON DELETE CASCADE,
    UNIQUE KEY uk_stream_version (stream_id, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE event_publisher (
    publisher_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    event_type VARCHAR(100) NOT NULL,
    last_published_position BIGINT NOT NULL DEFAULT 0,
    last_published_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE projection_state (
    projection_name VARCHAR(100) PRIMARY KEY,
    publisher_id BIGINT NULL,
    last_processed_position BIGINT NOT NULL DEFAULT 0,
    status ENUM('running', 'rebuilding', 'stopped', 'failed') DEFAULT 'running',
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    error_message TEXT NULL,
    FOREIGN KEY (publisher_id) REFERENCES event_publisher(publisher_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE command_log (
    command_id VARCHAR(36) PRIMARY KEY COMMENT 'UUID, returned as CommandResponse.commandId',
    idempotency_key VARCHAR(64) NULL,
    request_hash CHAR(64) NULL
        COMMENT 'SHA-256 over account, method, path and body - what the idempotency key stands for',
    command_type VARCHAR(100) NOT NULL,
    issued_by_participant_id INT NULL,
    issued_by VARCHAR(255) NULL COMMENT 'Username from the verified token',
    aggregate_type VARCHAR(50) NULL,
    aggregate_id VARCHAR(100) NULL,
    status ENUM('accepted', 'processing', 'completed', 'failed') DEFAULT 'accepted',
    event_store_position BIGINT NULL,
    resource_id INT NULL,
    http_status SMALLINT NULL COMMENT 'Status of the original response, replayed on an idempotent retry',
    response_body JSON NULL,
    error_message TEXT NULL,
    correlation_id VARCHAR(36) NULL,
    accepted_at DATETIME(6) NOT NULL,
    completed_at DATETIME(6) NULL,
    FOREIGN KEY (issued_by_participant_id) REFERENCES participant(participant_id) ON DELETE SET NULL,
    UNIQUE KEY uk_idempotency_key (idempotency_key),
    INDEX idx_status (status),
    INDEX idx_correlation_id (correlation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- B-32: draws and quotes fetched from the lottery company.
--
-- `draw_import` carries the rule that each draw is asked about once: the row is
-- written before the request, and its key refuses a second one. `draw_quote`
-- holds what came back until an administrator confirms it. Neither is a read
-- model - nothing in the event store says what they contain - and both refer to
-- a draw by its date, because the quotes may be there before the draw is.
CREATE TABLE draw_import (
    kind ENUM('numbers', 'quotes') NOT NULL,
    draw_date DATE NOT NULL,
    outcome ENUM('asked', 'imported', 'failed') NOT NULL COMMENT 'asked: the run died before it had an answer',
    failure TEXT NULL COMMENT 'Why nothing came of it',
    asked_at DATETIME(6) NOT NULL,
    PRIMARY KEY (kind, draw_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE draw_quote (
    draw_date DATE PRIMARY KEY,
    amounts JSON NOT NULL COMMENT 'Winning class -> what one row was paid',
    fetched_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- B-33: where a participant can be written to.
--
-- Beside the participant rather than a column of it: that table is a read model,
-- and a rebuild empties it. No foreign key either, for the same reason - it
-- would take the addresses along. And no event carries them, because the event
-- log cannot forget and an address has to be erasable.
CREATE TABLE participant_contact (
    participant_id INT PRIMARY KEY COMMENT 'No foreign key: a rebuild empties participant',
    email VARCHAR(254) NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- B-34: mails that are to be sent.
--
-- It says what a mail is about and what has become of it, and holds neither text
-- nor address. No foreign key, because both tables it refers to are read models:
-- a rebuild empties them, and it must not send anything a second time.
CREATE TABLE notification (
    notification_id INT AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('registration_received', 'registration_approved', 'fee_charged') NOT NULL,
    reference INT NOT NULL COMMENT 'The participant, for fee_charged the fee',
    status ENUM('waiting', 'sent', 'skipped', 'failed') NOT NULL DEFAULT 'waiting'
        COMMENT 'skipped: nothing to say any more, or no address. failed: given up',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uk_kind_reference (kind, reference),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which of database/migrations/ this database has seen (see its README.md).
--
-- This file is the schema of the current version and is only ever read into an
-- empty data directory; the migrations are the same changes as steps, for a
-- database that already holds data. A fresh installation therefore runs them
-- too, where they find everything in place and do nothing but write their line
-- here - which is what makes "has this database been migrated?" one question
-- with one answer, however the database came about.
CREATE TABLE schema_migration (
    version VARCHAR(20) PRIMARY KEY COMMENT 'The file name up to the first underscore',
    name VARCHAR(191) NOT NULL,
    applied_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Projektionen
-- ============================================================

-- One row per projector (see src/Infrastructure/Projection). The names have to
-- match Projector::name(), because that is how a rebuild finds its state.
INSERT INTO projection_state (projection_name, last_processed_position, status) VALUES
('participant_read_model', 0, 'running'),
('tipp_year_read_model', 0, 'running'),
('bet_period_read_model', 0, 'running'),
('bet_row_read_model', 0, 'running'),
('ticket_read_model', 0, 'running'),
('draw_read_model', 0, 'running'),
('fee_read_model', 0, 'running');
