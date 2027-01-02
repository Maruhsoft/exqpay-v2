-- Malware lifecycle audit, trusted funding credits and treasury statement reconciliation.
CREATE TABLE kyc_document_lifecycle_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 document_id BIGINT UNSIGNED NOT NULL,
 submission_id BIGINT UNSIGNED NOT NULL,
 event_type ENUM('retention_deleted','legal_hold','restored') NOT NULL,
 reason VARCHAR(255) NOT NULL,
 created_at DATETIME(6) NOT NULL,
 KEY ix_kyc_lifecycle_submission(submission_id,created_at),
 CONSTRAINT fk_kyc_lifecycle_document FOREIGN KEY(document_id) REFERENCES customer_kyc_documents(id),
 CONSTRAINT fk_kyc_lifecycle_submission FOREIGN KEY(submission_id) REFERENCES customer_kyc_submissions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE financial_funding_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 customer_id BIGINT UNSIGNED NOT NULL,
 financial_account_id BIGINT UNSIGNED NOT NULL,
 source_reference VARCHAR(160) NOT NULL,
 idempotency_key VARCHAR(120) NOT NULL,
 ledger_transaction_id BIGINT UNSIGNED NOT NULL,
 amount_minor BIGINT UNSIGNED NOT NULL,
 currency_code CHAR(3) NOT NULL,
 status ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
 confirmed_at DATETIME(6) NOT NULL,
 created_at DATETIME(6) NOT NULL,
 UNIQUE KEY uq_funding_source(source_reference),
 UNIQUE KEY uq_funding_idempotency(idempotency_key),
 UNIQUE KEY uq_funding_ledger_transaction(ledger_transaction_id),
 KEY ix_funding_customer_created(customer_id,created_at),
 CONSTRAINT fk_funding_customer FOREIGN KEY(customer_id) REFERENCES customers(id),
 CONSTRAINT fk_funding_account FOREIGN KEY(financial_account_id) REFERENCES financial_accounts(id),
 CONSTRAINT fk_funding_ledger FOREIGN KEY(ledger_transaction_id) REFERENCES ledger_transactions(id),
 CONSTRAINT chk_funding_amount CHECK(amount_minor>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE treasury_statement_lines (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 source_reference VARCHAR(160) NOT NULL,
 amount_minor BIGINT UNSIGNED NOT NULL,
 currency_code CHAR(3) NOT NULL,
 statement_date DATE NOT NULL,
 reconciliation_status ENUM('unmatched','matched','mismatch') NOT NULL DEFAULT 'unmatched',
 funding_event_id BIGINT UNSIGNED NULL,
 mismatch_reason VARCHAR(255) NULL,
 created_at DATETIME(6) NOT NULL,
 reconciled_at DATETIME(6) NULL,
 UNIQUE KEY uq_treasury_statement_source(source_reference),
 KEY ix_treasury_reconciliation_status(reconciliation_status,statement_date),
 CONSTRAINT fk_treasury_statement_funding FOREIGN KEY(funding_event_id) REFERENCES financial_funding_events(id),
 CONSTRAINT chk_treasury_statement_amount CHECK(amount_minor>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO permissions(code,description) VALUES
 ('treasury.reconcile','View and reconcile treasury funding statements');
INSERT IGNORE INTO role_permissions(role_id,permission_id)
 SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code='treasury.reconcile' WHERE r.code IN ('owner','finance');
