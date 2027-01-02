-- Legal holds suspend automated KYC document deletion until explicitly released.
ALTER TABLE customer_kyc_documents
 ADD COLUMN legal_hold_at DATETIME(6) NULL AFTER deleted_at,
 ADD COLUMN legal_hold_by BIGINT UNSIGNED NULL AFTER legal_hold_at,
 ADD COLUMN legal_hold_reason VARCHAR(255) NULL AFTER legal_hold_by,
 ADD KEY ix_kyc_documents_legal_hold(legal_hold_at,deleted_at),
 ADD CONSTRAINT fk_kyc_documents_legal_hold_admin FOREIGN KEY(legal_hold_by) REFERENCES admins(id);
INSERT IGNORE INTO permissions(code,description) VALUES
 ('kyc.retention.manage','Place and release legal holds on KYC documents');
INSERT IGNORE INTO role_permissions(role_id,permission_id)
 SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code='kyc.retention.manage' WHERE r.code IN ('owner','compliance');
