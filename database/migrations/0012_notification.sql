-- 0012: mails that are to be sent (B-34)
--
-- It says what a mail is about and what has become of it, and holds neither text
-- nor address. No foreign key, because both tables it refers to are read models:
-- a rebuild empties them, and it must not send anything a second time.
--
-- Idempotent: it carries IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS notification (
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
