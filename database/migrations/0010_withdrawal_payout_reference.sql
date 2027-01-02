ALTER TABLE withdrawal_requests
 ADD COLUMN payout_reference VARCHAR(160) NULL AFTER review_reason;
