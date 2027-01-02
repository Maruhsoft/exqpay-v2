# KYC and bank-beneficiary enforcement

This document describes the current Exqpay v2 implementation. The customer/admin journeys and withdrawal reservation workflow are implemented on this feature branch; they are not a statement that external bank verification or payout rails are connected.

## KYC data lifecycle

Migration `0005_customer_kyc_lifecycle.sql` adds customer verification status and level, versioned submissions, private document metadata and review events. Migration `0009_kyc_customer_audit_actors.sql` records customer and administrator actors. Identity document numbers are encrypted with a dedicated application key and stored with a keyed fingerprint; raw document numbers are never returned by APIs.

Customer states: `not_started`, `pending`, `action_required`, `approved`, `rejected`. A resubmission creates a new numbered submission; pending submissions cannot be duplicated, approved accounts cannot self-resubmit, and prior submissions remain in history.

The customer interface is `/customer/compliance.html`; the administrator review interface is `/admin/compliance.html`. Customers submit identity details and a required front image/PDF, with optional back, selfie and address proof. Administrators can inspect submission metadata and documents, request more information, approve at a KYC level, or reject with a reason.

`KycEligibility` checks active customer status, approved KYC state and the configured minimum level. The withdrawal command invokes this guard inside its database transaction. Other restricted financial commands must invoke the same guard before they are enabled.

## Private document handling

`PrivateDocumentStorage` stores random-key files outside the public web root, applies restrictive directory/file permissions, checks the resolved storage path, detects MIME from file bytes, checks image/PDF signatures and enforces the configured per-file size. Document bytes are only served through an authenticated administrator route requiring `kyc.read` permission and fresh MFA. Successful document access is recorded in the central security event log with submission/document identifiers. The database stores metadata and opaque storage keys, not public URLs.

Uploads now require a successful ClamAV scan before private storage. Configure the private clamd endpoint with `KYC_AV_HOST`/`KYC_AV_PORT`; uploads fail closed when the scanner is unavailable. `bin/purge-kyc-documents.php` applies the configured retention window to terminal submissions, retains metadata and appends deletion audit events. See `docs/integrations/operational-financial-and-compliance-rails.md` for deployment configuration and scheduling. See `docs/compliance/kyc-bank-withdrawal-workflows.md` for required hosting and key configuration.

## Bank beneficiary lifecycle

Migration `0006_customer_bank_whitelist.sql` adds customer-owned bank accounts, encrypted account numbers, keyed fingerprints, ownership status, explicit whitelist status and append-only account events. Customers add bank details from `/customer/compliance.html`. New accounts remain pending.

The default ownership method is controlled `manual_review`. A provider-neutral HTTPS bank name-enquiry adapter can be configured through `BANK_VERIFICATION_API_URL` and `BANK_VERIFICATION_API_TOKEN`; a confirmed provider response records the returned account name and reference as provider-verified. No named provider is contracted or connected yet. Administrators must still explicitly whitelist provider-verified accounts; provider failure never silently marks an account verified. A separate, reasoned administrator action adds the account to the whitelist. Block and revoke actions are also audited. KYC legal name and account name are shown together in the admin review queue to assist the manual check.

A bank destination is eligible only when it belongs to the authenticated customer, is active, ownership-verified, explicitly whitelisted and currency-matched. `BankAccountWhitelist::requireEligibleDestination()` enforces these checks with a row lock inside the withdrawal transaction and returns only masked account details. Withdrawal requests accept a bank-account ID, never arbitrary bank/account details.

## Withdrawal ledger lifecycle

Migrations `0007`–`0011` add financial accounts, withdrawal requests, idempotency, journal entries, payout references and a controlled chart of accounts. The withdrawal service checks KYC, locks the eligible beneficiary and funded financial account, checks available balance, creates the request, reserves funds and writes equal debit/credit journal entries.

Rejection releases the reservation with the inverse journal pair. Approval keeps the funds reserved. After an external/manual bank transfer has actually completed, an administrator records the bank reference and marks the withdrawal paid; the ledger then debits the customer reserved-liability subledger and credits the treasury cash control account. This workflow does not initiate bank transfers and does not fund customer accounts.

## Remaining production requirements

- Add malware scanning and retention/deletion jobs for KYC documents.
- Add a bank verification provider or a controlled evidence-upload process if manual review is not sufficient.
- Add access/deletion audit events for document handling and enforce any required separation-of-duties policy.
- Integrate customer account funding and reconciliation with the wider financial engine before withdrawals are enabled.
- Validate currency exponents in the customer UI; the current form uses two decimal places.
- Run end-to-end browser tests and a full security review before production rollout.
