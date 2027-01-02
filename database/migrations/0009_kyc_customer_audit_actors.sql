ALTER TABLE customer_kyc_review_events
 MODIFY COLUMN admin_id BIGINT UNSIGNED NULL,
 ADD COLUMN actor_type ENUM('customer','admin','system') NOT NULL DEFAULT 'admin' AFTER submission_id,
 ADD COLUMN actor_id BIGINT UNSIGNED NULL AFTER actor_type;
