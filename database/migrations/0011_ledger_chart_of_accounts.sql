CREATE TABLE ledger_accounts (
 code VARCHAR(80) PRIMARY KEY,
 account_class ENUM('asset','liability','equity','income','expense') NOT NULL,
 description VARCHAR(255) NOT NULL,
 is_system TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO ledger_accounts(code,account_class,description,created_at) VALUES
 ('customer_available','liability','Customer available balance subledger',UTC_TIMESTAMP(6)),
 ('customer_reserved','liability','Customer reserved balance subledger',UTC_TIMESTAMP(6)),
 ('treasury_cash','asset','Exqpay treasury cash control account',UTC_TIMESTAMP(6));
ALTER TABLE ledger_entries
 ADD CONSTRAINT fk_ledger_entry_chart_account FOREIGN KEY(ledger_account_code) REFERENCES ledger_accounts(code);
