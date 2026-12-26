-- 0011: where a participant can be written to (B-33)
--
-- Beside the participant rather than a column of it: that table is a read model,
-- and a rebuild empties it. No foreign key either, for the same reason - it
-- would take the addresses along. And no event carries them, because the event
-- log cannot forget and an address has to be erasable.
--
-- Idempotent: it carries IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS participant_contact (
    participant_id INT PRIMARY KEY COMMENT 'No foreign key: a rebuild empties participant',
    email VARCHAR(254) NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
