# Operational security review baseline

This is a control and deployment checklist, not a claim of independent penetration testing or a completed external security audit.

## Implemented controls in this branch

- KYC files are stored outside the web root with opaque random storage keys and restrictive filesystem permissions.
- File type is detected from content, image/PDF signatures are checked, and ClamAV scanning is fail-closed before storage.
- KYC document retrieval requires an authenticated administrator, the KYC read permission and fresh MFA; successful views are logged.
- Retention deletion is restricted to terminal submissions without legal holds, retains metadata and writes a lifecycle audit event. Administrators with the dedicated permission can place/release audited document-level legal holds with fresh MFA.
- Bank account numbers remain encrypted and fingerprinted; provider account-name enquiry never auto-whitelists a beneficiary.
- Funding credits require an HMAC-authenticated server-to-server request and an idempotency key; the balance update and double-entry ledger post share one database transaction.
- Treasury reconciliation matches source reference, amount and currency. It never credits a customer account.
- Withdrawal approval remains separate from actual payout. Settlement requires an approved withdrawal and a bank transfer reference.
- Treasury summary access requires the dedicated administrator permission; sensitive payout and KYC actions retain their existing fresh-MFA step-up.

## Required before production activation

1. Select and contract the bank verification provider, validate its endpoint/response contract, configure HTTPS credentials and test its bank coverage and name-matching semantics.
2. Provision ClamAV on a private network, restrict access to the daemon, configure signature updates, test clean/infected/inconclusive responses, and alert on scanner outages.
3. Set a legally approved KYC retention period and configure scheduled purging. Per-document legal holds now suspend deletion and are audited; backup expiry, disaster-recovery tests and deletion evidence still require operational configuration.
4. Authenticate the funding rail before forwarding cleared settlements; protect the webhook secret, rotate it, restrict network access where possible, and monitor replay/duplicate/mismatch events.
5. Reconcile actual treasury statements daily, investigate unmatched/mismatched lines, and ensure the source-reference mapping is immutable and auditable.
6. Review all financial permissions, separation of duties, admin MFA freshness, CSRF/session controls, rate limits, webhook replay resistance and audit-log retention.
7. Run credentialed Playwright journeys against a disposable environment covering customer KYC upload/resubmission, admin review, bank enquiry/whitelisting, funding webhook, balance display, withdrawal reserve/rejection/approval/paid settlement, and treasury reconciliation.
8. Perform independent threat modelling and penetration testing, including malicious document payloads, MIME spoofing, storage path attacks, SSRF against provider URLs, compromised webhook secrets, idempotency races, ledger imbalance and concurrent withdrawal/funding transactions.

## Known limitations

- The generic bank verification adapter is not connected to a named provider until a provider contract and credentials are supplied.
- The funding webhook is an integration boundary, not a payment processor. It must only receive confirmed, cleared funding.
- No automated bank payout is initiated. Exqpay treasury must execute the transfer through its approved bank channel before recording settlement.
- The browser suite covers shared portal mounts, KYC submission, bank registration, admin compliance queues, treasury summary rendering and mobile overflow using mocked API responses. It does not prove real-provider, authenticated production-like journeys or actual bank settlement.
- CodeQL scans JavaScript/TypeScript and GitHub Actions workflows. PHP is covered by syntax and integration tests, not CodeQL in this workflow; a clean automated scan does not replace manual review or penetration testing.
