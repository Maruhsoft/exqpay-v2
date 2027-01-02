-- Allow treasury statement reconciliation to match both customer funding and completed payouts.
ALTER TABLE treasury_statement_lines
 ADD COLUMN withdrawal_id BIGINT UNSIGNED NULL AFTER funding_event_id,
 ADD KEY ix_treasury_statement_withdrawal(withdrawal_id),
 ADD CONSTRAINT fk_treasury_statement_withdrawal FOREIGN KEY(withdrawal_id) REFERENCES withdrawal_requests(id),
 ADD CONSTRAINT chk_treasury_statement_single_match CHECK(funding_event_id IS NULL OR withdrawal_id IS NULL);
