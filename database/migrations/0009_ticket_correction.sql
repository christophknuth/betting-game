-- 0009: what has been paid for a fee, and what is credited for it (B-31)
--
-- A corrected ticket can change what a fee comes to after it was paid. From
-- then on `payment_status` alone does not say what is still owed: 12.50 with
-- 10.10 paid leaves 2.40, and 2.70 with 10.10 paid leaves 7.40 to give back.
-- That is credited with the yearly distribution, and the share says so.
--
-- Idempotent: the columns carry IF NOT EXISTS, and the UPDATE only finds paid
-- fees from before - one paid since always has its amount here.

ALTER TABLE fee
    ADD COLUMN IF NOT EXISTS paid_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00
        COMMENT 'What has come in for it - not always the amount, see B-31'
        AFTER amount;

UPDATE fee SET paid_amount = amount WHERE payment_status = 'paid' AND paid_amount = 0.00;

ALTER TABLE payout_share
    ADD COLUMN IF NOT EXISTS credited_fees DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Fees of the year that were paid too much'
        AFTER outstanding_fees;
