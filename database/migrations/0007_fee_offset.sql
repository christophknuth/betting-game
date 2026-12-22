-- 0007: a fee can be settled with the distribution
--
-- What somebody still owes at the end of the year is taken off their share.
-- That is as good as a payment, and the fee has to say so - left at `open` it
-- would be asked for a second time.
--
-- No row is touched. A distribution from before open fees were taken off paid
-- the full share, so a fee still open under it is still owed. Correcting it
-- (B-29) takes the fee off and settles it.
--
-- Idempotent: setting a column to the definition it already has changes nothing.

ALTER TABLE fee
    MODIFY COLUMN payment_status ENUM('open', 'paid', 'waived', 'offset') DEFAULT 'open'
        COMMENT 'offset: taken off the share of the yearly distribution';
