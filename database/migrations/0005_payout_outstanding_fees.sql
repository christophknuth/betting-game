-- 0005: what was taken off a payout share, and from what
--
-- A participant's open fees are deducted from their share of the yearly
-- distribution. The amount alone would not say so any more: 60.80 can be a
-- share of 60.80 or one of 80.00 with 19.20 still owed, and only the second
-- needs explaining to the person who gets it.
--
-- Idempotent: the columns carry IF NOT EXISTS, and the UPDATE only finds shares
-- from before - one written since always has its gross amount, and where that
-- is 0.00 so is the amount.

ALTER TABLE payout_share
    ADD COLUMN IF NOT EXISTS gross_amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Share of the winnings before open fees were taken off'
        AFTER participant_id;

ALTER TABLE payout_share
    ADD COLUMN IF NOT EXISTS outstanding_fees DECIMAL(12, 2) NOT NULL DEFAULT 0.00
        COMMENT 'Fees of the year still open when it was booked'
        AFTER gross_amount;

-- Nothing was deducted before this, so what was paid out is the whole share.
UPDATE payout_share SET gross_amount = amount WHERE gross_amount = 0.00 AND amount <> 0.00;
