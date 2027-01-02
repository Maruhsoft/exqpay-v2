# KYC, beneficiary and withdrawal workflows

## Customer journeys

- Open `/customer/compliance.html` after customer sign-in.
- Submit legal identity data and the front of the identity document. Back, selfie and proof-of-address files are optional.
- Accepted uploads are JPEG, PNG or PDF, checked by server-side MIME inspection and image/PDF signature checks.
- Documents are stored under `KYC_STORAGE_PATH`, outside the public web root, with random storage keys and restrictive filesystem permissions. The database stores metadata and the opaque storage key, never a public URL.
- The customer can view KYC status, administrator information requests and bank-beneficiary verification/whitelist status.
- Add a bank account. It remains pending until an administrator verifies ownership and separately whitelists it.
- Withdrawals can only reference a bank-account row owned by the authenticated customer, in the requested currency, active, ownership-verified and explicitly whitelisted.

## Administrator journeys

Open `/admin/compliance.html` after administrator sign-in.

- KYC queue: inspect submission details and documents, request more information, approve with a KYC level, or reject with a reason.
- Document bytes are only returned to administrators with the `kyc.read` permission and fresh MFA. Metadata listing requires the same permission.
- Bank queue: record a manual ownership verification decision, then separately whitelist, block or revoke the beneficiary. Every transition is audited.
- Withdrawal queue: approve or reject pending requests. Rejections release reserved funds. Approved requests remain reserved until the administrator records the completed bank transfer and its reference.
- Sensitive review, verification, whitelist and payout actions require the relevant RBAC permission, CSRF protection and fresh administrator MFA.

## Bank ownership verification mode

The current implementation deliberately uses `manual_review`. It does not claim to have connected a bank-name enquiry API, micro-deposit rail or payment provider. Administrators must verify ownership against an independent source before marking the account verified. Whitelisting is a separate decision. A provider adapter can be added later without weakening the server-side withdrawal checks.

## Withdrawal ledger lifecycle

Amounts are integer minor units. The customer API sends `amount_minor`, `currency_code`, `bank_account_id` and an `Idempotency-Key` header.

1. The request transaction checks active customer/KYC eligibility, locks the beneficiary row, verifies whitelist ownership/currency, locks the customer's financial account and checks available funds.
2. It creates a pending review withdrawal, increases `reserved_minor`, and posts a balanced debit/credit journal pair from `customer_available` to `customer_reserved`.
3. An administrator rejection releases the reservation and posts the inverse journal pair.
4. An administrator approval leaves the amount reserved pending an actual bank transfer.
5. Only after the bank transfer has been completed does an administrator mark the withdrawal paid with a bank reference. The transaction reduces balance and reserved amounts and posts a balanced pair from `customer_reserved` to `treasury_cash` using the controlled chart of accounts.

No bank payout is automatically initiated by this workflow. The app records the administrator's manual treasury payout confirmation. Repeated requests with the same customer idempotency key return the original request; reusing a key with different request details is rejected.

## Required environment and hosting configuration

Set unique secrets per environment:

- `KYC_STORAGE_PATH`: absolute private directory outside the document root, writable only by the PHP service account.
- `KYC_MAX_DOCUMENT_BYTES`: per-file upload limit (default 10 MiB).
- `KYC_DOCUMENT_NUMBER_KEY`: base64-encoded 32-byte key, dedicated to encrypted identity numbers.
- `BANK_ACCOUNT_ENCRYPTION_KEY`: separate base64-encoded 32-byte key for bank account numbers.
- `BANK_ACCOUNT_FINGERPRINT_KEY`: independent random key of at least 32 characters for keyed account-number fingerprints.
- `KYC_DOCUMENT_FINGERPRINT_KEY`: separate random key of at least 32 characters for keyed identity-document-number fingerprints.
- `MFA_ENCRYPTION_KEY`: remains dedicated to MFA secrets and OAuth PKCE verifier encryption.

For PHP hosting, set `upload_max_filesize=10M`, `post_max_size=42M`, and a suitable `max_file_uploads` (at least 4). Ensure the private storage directory is backed up securely and is never served by the web server. Key rotation requires a controlled decrypt/re-encrypt procedure; do not replace keys in place.

Apply migrations in order with the v2 migration runner. Migrations 0007–0011 add withdrawal accounts/journals, customer idempotency, KYC actor audit metadata, payout references and the controlled chart of accounts. The migrations are additive and must only run against the separate Exqpay v2 database.

## Current limits

- The bank verification adapter is manual review only; there is no bank provider lookup or micro-deposit integration.
- The withdrawal payout is recorded after an external/manual treasury transfer; this code does not send funds to a bank.
- The ledger workflow expects a funded `financial_accounts` row. It does not create funds or import balances; account funding/crediting must be performed by the financial engine.
- Administrator document reads are recorded in the security event log. Upload validation checks content type/signatures but does not yet integrate an antivirus scanner. Production deployment should add malware scanning and audited retention/deletion before enabling document review.
- Currency minor-unit conversion must follow the configured currency exponent in the customer-facing withdrawal form; the current form uses two decimal places and must not be used for zero-decimal currencies without that adjustment.


## Operational integrations

Document malware scanning and retention, bank name-enquiry configuration, HMAC-authenticated customer funding, and treasury statement reconciliation are documented in `docs/integrations/operational-financial-and-compliance-rails.md`. Browser tests run in Playwright; see `docs/security/operational-security-review.md` for the production security review and remaining independent assurance requirements.
