# Operational compliance and financial integrations

## KYC malware scanning

Every uploaded identity document is scanned before it is moved into private storage. Scanning is fail-closed: if ClamAV is not configured, unavailable, times out or returns an inconclusive response, the upload is rejected and no document is accepted.

Run a maintained ClamAV daemon on a private network and set:

- `KYC_AV_HOST`: private hostname/IP reachable from the PHP application.
- `KYC_AV_PORT`: clamd TCP port (default 3310).
- `KYC_STORAGE_PATH`: absolute private directory outside the public web root.
- `KYC_MAX_DOCUMENT_BYTES`: maximum upload size (default 10 MiB).

Do not expose clamd to the public internet. Keep signatures updated and monitor daemon health. The scanner integration uses ClamAV's INSTREAM protocol and does not invoke a shell.

## Retention and deletion

The CLI job `php bin/purge-kyc-documents.php [batch-size]` deletes document bytes only for approved, rejected or superseded submissions older than the retention window. Pending and action-required submissions are never purged. Deleted metadata remains as an audit record with `deleted_at`, and a lifecycle event is appended.

Configure `KYC_DOCUMENT_RETENTION_DAYS` (default 365; allowed 30–3650) according to the applicable legal and regulatory schedule. Schedule the CLI job daily from cron or the hosting scheduler. Back up the database and private document volume before rollout; define a legal-hold process before using automated deletion in production.

## Bank name enquiry

The bank verification adapter is provider-neutral. Configure:

- `BANK_VERIFICATION_API_URL`: HTTPS endpoint accepting a JSON POST with `country_code`, `currency_code`, `bank_code` and `account_number`.
- `BANK_VERIFICATION_API_TOKEN`: bearer token held only in server environment.

Expected successful response:

```json
{
  "data": {
    "account_name": "Verified Account Name",
    "reference": "provider-unique-reference"
  }
}
```

A provider-confirmed account name is stored as ownership-verified with the provider reference. It is not automatically whitelisted: administrator approval remains a separate control. When no provider is configured, the existing manual review path remains active. Provider failures do not silently downgrade to manual verification.

No bank provider has been selected or credentials supplied in this repository. The adapter is ready for a contracted provider; it must not be enabled against an unverified endpoint contract.

## Customer funding and treasury reconciliation

Only a trusted funding rail should call `POST /api/v1/webhooks/funding/confirmed`. Set `FUNDING_WEBHOOK_SECRET` to at least 32 random characters. The caller sends the lowercase hexadecimal HMAC-SHA256 of the exact raw request body in `X-Exqpay-Signature`, plus a unique `Idempotency-Key` header.

Body:

```json
{
  "customer_id": 123,
  "amount_minor": 250000,
  "currency_code": "NGN",
  "source_reference": "unique-cleared-settlement-reference"
}
```

The event is posted atomically to the customer's financial account and double-entry ledger. Duplicate idempotency keys return the original event; key reuse with changed values is rejected. Do not send pending, failed, reversed or merely initiated payments to this endpoint. Authenticate the upstream provider independently and call this endpoint only after settlement is confirmed.

Treasury statement reconciliation is a separate control. Supply a bank/treasury statement CSV to `php bin/reconcile-treasury.php /secure/path/statement.csv` with this exact header:

```csv
source_reference,amount_minor,currency_code,statement_date
```

Rows are matched against confirmed funding references or completed withdrawal payout references with exact amount/currency. Unmatched and mismatched lines remain visible in `treasury_statement_lines`; reconciliation never creates a customer credit or marks a withdrawal paid. Administrators with `treasury.reconcile` and fresh MFA can view the reconciliation summary at `GET /api/v1/admin/treasury/reconciliation`.

This integration posts incoming customer funding only. It does not initiate bank transfers or mark a withdrawal paid. Exqpay treasury must execute the payout through its approved banking channel, then an authorized administrator records the actual bank transfer reference in the existing withdrawal settlement journey.

## Browser tests

Run `npm install --no-package-lock`, `npx playwright install chromium`, then `npm run test:e2e`. The CI workflow runs the browser suite against the PHP built-in server with mocked session/API responses. It validates public/customer/admin mounts, customer KYC submission, provider-verified bank registration, admin queues, and mobile overflow. It is not a substitute for credentialed end-to-end testing against a fully seeded disposable environment.
