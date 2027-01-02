-- Operational workflow and double-entry ledger foundation for fiat withdrawals.
CREATE TABLE financial_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 customer_id BIGINT UNSIGNED NOT NULL,
 currency_code CHAR(3) NOT NULL,
 balance_minor BIGINT NOT NULL DEFAULT 0,
 reserved_minor BIGINT NOT NULL DEFAULT 0,
 created_at DATETIME(6) NOT NULL,
 updated_at DATETIME(6) NOT NULL,
 UNIQUE KEY uq_financial_account_customer_currency(customer_id,currency_code),
 CONSTRAINT fk_financial_account_customer FOREIGN KEY(customer_id) REFERENCES customers(id),
 CONSTRAINT chk_financial_account_nonnegative CHECK(balance_minor>=0 AND reserved_minor>=0 AND reserved_minor<=balance_minor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE ledger_transactions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 public_reference CHAR(26) NOT NULL UNIQUE,
 transaction_type ENUM('withdrawal_reserve','withdrawal_release','withdrawal_settlement','credit','debit','adjustment') NOT NULL,
 status ENUM('posted','reversed') NOT NULL DEFAULT 'posted',
 idempotency_key VARCHAR(120) NOT NULL UNIQUE,
 description VARCHAR(255) NOT NULL,
 created_at DATETIME(6) NOT NULL,
 KEY ix_ledger_type_created(transaction_type,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE ledger_entries (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 transaction_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NULL,
 ledger_account_code VARCHAR(80) NOT NULL DEFAULT 'customer_available',
 entry_type ENUM('debit','credit') NOT NULL,
 amount_minor BIGINT UNSIGNED NOT NULL,
 currency_code CHAR(3) NOT NULL,
 created_at DATETIME(6) NOT NULL,
 KEY ix_ledger_account_created(account_id,created_at),
 CONSTRAINT fk_ledger_entry_transaction FOREIGN KEY(transaction_id) REFERENCES ledger_transactions(id),
 CONSTRAINT fk_ledger_entry_account FOREIGN KEY(account_id) REFERENCES financial_accounts(id),
 CONSTRAINT chk_ledger_entry_amount CHECK(amount_minor>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE withdrawal_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 public_reference CHAR(26) NOT NULL UNIQUE,
 customer_id BIGINT UNSIGNED NOT NULL,
 financial_account_id BIGINT UNSIGNED NOT NULL,
 bank_account_id BIGINT UNSIGNED NOT NULL,
 amount_minor BIGINT UNSIGNED NOT NULL,
 fee_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
 currency_code CHAR(3) NOT NULL,
 status ENUM('pending_review','approved','rejected','paid','cancelled') NOT NULL DEFAULT 'pending_review',
 customer_note VARCHAR(500) NULL,
 review_reason VARCHAR(1000) NULL,
 reviewed_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME(6) NULL,
 created_at DATETIME(6) NOT NULL,
 updated_at DATETIME(6) NOT NULL,
 KEY ix_withdrawal_review_queue(status,created_at),
 KEY ix_withdrawal_customer(customer_id,created_at),
 CONSTRAINT fk_withdrawal_customer FOREIGN KEY(customer_id) REFERENCES customers(id),
 CONSTRAINT fk_withdrawal_account FOREIGN KEY(financial_account_id) REFERENCES financial_accounts(id),
 CONSTRAINT fk_withdrawal_bank FOREIGN KEY(bank_account_id) REFERENCES customer_bank_accounts(id),
 CONSTRAINT fk_withdrawal_reviewer FOREIGN KEY(reviewed_by) REFERENCES admins(id),
 CONSTRAINT chk_withdrawal_amount CHECK(amount_minor>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE withdrawal_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 withdrawal_id BIGINT UNSIGNED NOT NULL,
 actor_type ENUM('customer','admin','system') NOT NULL,
 actor_id BIGINT UNSIGNED NULL,
 event_type ENUM('requested','approved','rejected','marked_paid','cancelled') NOT NULL,
 reason VARCHAR(1000) NULL,
 created_at DATETIME(6) NOT NULL,
 KEY ix_withdrawal_event(withdrawal_id,created_at),
 CONSTRAINT fk_withdrawal_event FOREIGN KEY(withdrawal_id) REFERENCES withdrawal_requests(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO permissions(code,description) VALUES
 ('kyc.read','View identity verification submissions'),
 ('kyc.review','Review identity verification submissions'),
 ('bank_accounts.read','View customer bank beneficiaries'),
 ('bank_accounts.verify','Verify bank-account ownership'),
 ('bank_accounts.whitelist','Whitelist, block or revoke bank beneficiaries'),
 ('withdrawals.request','Request customer withdrawals'),
 ('withdrawals.review','Review and settle customer withdrawals');
INSERT IGNORE INTO role_permissions(role_id,permission_id)
 SELECT r.id,p.id FROM roles r CROSS JOIN permissions p
 WHERE r.code='owner' AND p.code IN ('kyc.read','kyc.review','bank_accounts.read','bank_accounts.verify','bank_accounts.whitelist','withdrawals.read','withdrawals.review');
INSERT IGNORE INTO role_permissions(role_id,permission_id)
 SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('kyc.read','kyc.review','bank_accounts.read','bank_accounts.verify','bank_accounts.whitelist')
 WHERE r.code='compliance_support';
INSERT IGNORE INTO role_permissions(role_id,permission_id)
 SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('bank_accounts.read','withdrawals.review')
 WHERE r.code='finance';
