ALTER TABLE withdrawal_requests
 ADD COLUMN idempotency_key VARCHAR(120) NOT NULL AFTER public_reference,
 ADD UNIQUE KEY uq_withdrawal_customer_idempotency(customer_id,idempotency_key);
