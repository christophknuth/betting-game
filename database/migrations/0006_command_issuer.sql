-- 0006: who issued a command, and which request it was
--
-- `issued_by` is the account's name from the verified token. The column next to
-- it, issued_by_participant_id, was never written and cannot take its place: an
-- administrator need not be a participant.
--
-- `request_hash` ties an idempotency key to one request of one account. Without
-- it a key was honoured for whatever came with it, and the second caller was
-- handed the first one's answer.
--
-- Both stay NULL for commands from before. Nothing is invented for them, and a
-- key without a hash is replayed as it always was.

ALTER TABLE command_log
    ADD COLUMN IF NOT EXISTS request_hash CHAR(64) NULL
        COMMENT 'SHA-256 over account, method, path and body - what the idempotency key stands for'
        AFTER idempotency_key;

ALTER TABLE command_log
    ADD COLUMN IF NOT EXISTS issued_by VARCHAR(255) NULL
        COMMENT 'Username from the verified token'
        AFTER issued_by_participant_id;
