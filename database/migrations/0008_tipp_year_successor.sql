-- 0008: which tipp year runs next (B-19)
--
-- Nullable, because most years do not know yet. The unique key carries the rule
-- that a year follows at most one other; equal NULLs do not collide in it.
--
-- Idempotent: column, key and constraint each carry IF NOT EXISTS.

ALTER TABLE tipp_year
    ADD COLUMN IF NOT EXISTS successor_id INT NULL
        COMMENT 'The tipp year that starts when this one is over'
        AFTER processing_fee_multi_week;

ALTER TABLE tipp_year
    ADD UNIQUE KEY IF NOT EXISTS uk_successor (successor_id)
        COMMENT 'Enforces: a tipp year follows at most one other';

ALTER TABLE tipp_year
    ADD CONSTRAINT fk_tipp_year_successor
        FOREIGN KEY IF NOT EXISTS (successor_id) REFERENCES tipp_year(tipp_year_id) ON DELETE SET NULL;
