const { test, expect } = require('@playwright/test');
const ok = data => ({ success: true, data, meta: { request_id: 'browser-test' } });
test.beforeEach(async ({ page }) => {
  await page.route('**/api/v1/**', route => route.fulfill({
    status: 401,
    contentType: 'application/json',
    body: JSON.stringify({ success: false, error: { code: 'UNAUTHENTICATED', message: 'Sign in required.' } })
  }));
});
for (const [path, view] of [
  ['/','public'],
  ['/customer/','customer'],
  ['/admin/','admin'],
  ['/customer/compliance.html','customer-compliance'],
  ['/admin/compliance.html','admin-compliance']
]) {
  test(`${view} experience mounts the shared template engine`, async ({ page }) => {
    await page.goto(path);
    await expect(page.locator(`main[data-exq-view="${view}"]`)).toBeAttached();
    await expect(page.locator('style')).toHaveCount(1);
    await expect(page.locator('body')).not.toContainText('undefined');
  });
}
test('customer can submit a KYC application and sees the pending state', async ({ page }) => {
  await page.unroute('**/api/v1/**');
  await page.context().addCookies([{ name: 'exqpay_csrf_customer', value: 'browser-test-token', url: 'http://127.0.0.1:8080' }]);
  let submitted = false;
  await page.route('**/api/v1/customer/financial-accounts', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/customer/kyc', route => route.fulfill({ json: ok({ kyc_status: submitted ? 'pending' : 'not_started', kyc_level: 'none' }) }));
  await page.route('**/api/v1/customer/kyc/submissions', route => route.request().method() === 'POST'
    ? (submitted = true, route.fulfill({ status: 201, json: ok({ submission_id: 91, status: 'pending' }) }))
    : route.fulfill({ json: ok({ items: submitted ? [{ id: 91, submission_number: 1, legal_name: 'Browser Test Customer', document_type: 'national_id', status: 'pending', submitted_at: '2027-01-02' }] : [] }) }));
  await page.route('**/api/v1/customer/bank-accounts', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/customer/withdrawals', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.goto('/customer/compliance.html');
  await page.locator('#kyc-form [name="legal_name"]').fill('Browser Test Customer');
  await page.locator('#kyc-form [name="date_of_birth"]').fill('1990-01-01');
  await page.locator('#kyc-form [name="country_code"]').fill('NG');
  await page.locator('#kyc-form [name="document_number"]').fill('TEST-123456');
  await page.locator('#kyc-form [name="residential_address"]').fill('12 Browser Test Road, Abuja');
  await page.locator('#kyc-form [name="identity_front"]').setInputFiles({ name: 'identity.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4 browser test') });
  await page.getByRole('button', { name: 'Submit for verification' }).click();
  await expect(page.locator('#kyc-message')).toContainText('awaiting review');
  await expect(page.locator('#kyc-status')).toContainText('pending');
  await expect(page.locator('#kyc-history')).toContainText('Browser Test Customer');
});
test('customer bank registration shows provider verification but awaits whitelist approval', async ({ page }) => {
  await page.unroute('**/api/v1/**');
  await page.context().addCookies([{ name: 'exqpay_csrf_customer', value: 'browser-test-token', url: 'http://127.0.0.1:8080' }]);
  let added = false;
  await page.route('**/api/v1/customer/financial-accounts', route => route.fulfill({ json: ok({ items: [{ currency_code: 'NGN', balance_minor: 100000, reserved_minor: 0, available_minor: 100000 }] }) }));
  await page.route('**/api/v1/customer/kyc', route => route.fulfill({ json: ok({ kyc_status: 'approved', kyc_level: 'standard' }) }));
  await page.route('**/api/v1/customer/kyc/submissions', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/customer/withdrawals', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/customer/bank-accounts', route => route.request().method() === 'POST'
    ? (added = true, route.fulfill({ status: 201, json: ok({ bank_account_id: 44, ownership_status: 'verified', whitelist_status: 'pending', verification_method: 'provider_lookup' }) }))
    : route.fulfill({ json: ok({ items: added ? [{ id: 44, bank_name: 'Test Bank', account_name: 'Verified Account', account_number_last4: '6789', currency_code: 'NGN', ownership_status: 'verified', whitelist_status: 'pending', verification_method: 'provider_lookup', verification_reference: 'provider-ref-44' }] : [] }) }));
  await page.goto('/customer/compliance.html');
  await page.locator('#bank-form [name="bank_name"]').fill('Test Bank');
  await page.locator('#bank-form [name="bank_code"]').fill('001');
  await page.locator('#bank-form [name="account_number"]').fill('0123456789');
  await page.locator('#bank-form [name="account_name"]').fill('Customer Supplied Name');
  await page.getByRole('button', { name: 'Add bank account' }).click();
  await expect(page.locator('#bank-message')).toContainText('Awaiting administrator whitelist approval');
  await expect(page.locator('#bank-list')).toContainText('Verified Account');
  await expect(page.locator('#bank-list')).toContainText('verified / pending');
});
test('admin compliance queues render KYC, bank, withdrawal and treasury sections', async ({ page }) => {
  await page.unroute('**/api/v1/**');
  await page.route('**/api/v1/admin/kyc/submissions**', route => route.fulfill({ json: ok({ items: [{ id: 7, legal_name: 'KYC Test Person', country_code: 'NG', document_type: 'national_id', email: 'kyc@example.test', date_of_birth: '1990-01-01', submission_number: 1, status: 'pending' }] }) }));
  await page.route('**/api/v1/admin/kyc/documents**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/bank-accounts**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/withdrawals**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/treasury/reconciliation', route => route.fulfill({ json: ok({ items: [{ reconciliation_status: 'matched', currency_code: 'NGN', line_count: 2, amount_minor: 500000 }] }) }));
  await page.goto('/admin/compliance.html');
  await expect(page.locator('#kyc-queue')).toContainText('KYC Test Person');
  await expect(page.locator('#bank-queue')).toContainText('No bank beneficiaries');
  await expect(page.locator('#withdrawal-queue')).toContainText('No withdrawals');
  await expect(page.locator('#treasury-summary')).toContainText('matched');
});
test('customer and admin compliance views have no horizontal overflow on mobile', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  for (const path of ['/customer/compliance.html','/admin/compliance.html']) {
    await page.goto(path);
    await expect(page.locator('main.main')).toBeVisible();
    const width = await page.evaluate(() => document.documentElement.scrollWidth);
    expect(width).toBeLessThanOrEqual(390);
  }
});

test('admin KYC review actions are visible for pending submissions', async ({ page }) => {
  await page.unroute('**/api/v1/**');
  await page.route('**/api/v1/admin/kyc/submissions**', route => route.fulfill({
    json: ok({ items: [{
      id: 72,
      legal_name: 'Review Test Customer',
      country_code: 'NG',
      document_type: 'national_id',
      email: 'review@example.test',
      date_of_birth: '1990-01-01',
      submission_number: 1,
      status: 'pending'
    }] })
  }));
  await page.route('**/api/v1/admin/kyc/documents**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/bank-accounts**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/withdrawals**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/treasury/reconciliation', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.goto('/admin/compliance.html');
  const row = page.locator('#kyc-queue .row').filter({ hasText: 'Review Test Customer' });
  await expect(row).toBeVisible();
  await expect(row.getByRole('button', { name: 'Request information' })).toBeVisible();
  await expect(row.getByRole('button', { name: 'Approve' })).toBeVisible();
  await expect(row.getByRole('button', { name: 'Reject' })).toBeVisible();
});

test('admin bank beneficiary controls follow ownership and whitelist state', async ({ page }) => {
  await page.unroute('**/api/v1/**');
  await page.route('**/api/v1/admin/kyc/submissions**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/kyc/documents**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/bank-accounts**', route => route.fulfill({ json: ok({ items: [
    { id: 81, bank_name: 'Pending Bank', account_name: 'Pending Owner', account_number_last4: '1111', email: 'pending@example.test', kyc_status: 'approved', kyc_legal_name: 'Pending Owner', ownership_status: 'pending', whitelist_status: 'pending', verification_method: 'provider_lookup' },
    { id: 82, bank_name: 'Verified Bank', account_name: 'Verified Owner', account_number_last4: '2222', email: 'verified@example.test', kyc_status: 'approved', kyc_legal_name: 'Verified Owner', ownership_status: 'verified', whitelist_status: 'pending', verification_method: 'manual' },
    { id: 83, bank_name: 'Approved Bank', account_name: 'Approved Owner', account_number_last4: '3333', email: 'approved@example.test', kyc_status: 'approved', kyc_legal_name: 'Approved Owner', ownership_status: 'verified', whitelist_status: 'whitelisted', verification_method: 'manual' },
    { id: 84, bank_name: 'Revoked Bank', account_name: 'Revoked Owner', account_number_last4: '4444', email: 'revoked@example.test', kyc_status: 'approved', kyc_legal_name: 'Revoked Owner', ownership_status: 'verified', whitelist_status: 'revoked', verification_method: 'manual' }
  ] }) }));
  await page.route('**/api/v1/admin/withdrawals**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/treasury/reconciliation', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.goto('/admin/compliance.html');
  const pending = page.locator('#bank-queue .row').filter({ hasText: 'Pending Bank' });
  const verified = page.locator('#bank-queue .row').filter({ hasText: 'Verified Bank' });
  const approved = page.locator('#bank-queue .row').filter({ hasText: 'Approved Bank' });
  const revoked = page.locator('#bank-queue .row').filter({ hasText: 'Revoked Bank' });
  await expect(pending.getByRole('button', { name: 'Verify ownership' })).toBeVisible();
  await expect(pending.getByRole('button', { name: 'Fail verification' })).toBeVisible();
  await expect(pending.getByRole('button', { name: 'Whitelist' })).toHaveCount(0);
  await expect(verified.getByRole('button', { name: 'Whitelist' })).toBeVisible();
  await expect(approved.getByRole('button', { name: 'Block' })).toBeVisible();
  await expect(approved.getByRole('button', { name: 'Revoke' })).toBeVisible();
  await expect(revoked.getByRole('button', { name: 'Revoke' })).toHaveCount(0);
  await expect(revoked.getByRole('button', { name: 'Whitelist' })).toHaveCount(0);
});

test('admin withdrawal actions are restricted to the correct ledger states', async ({ page }) => {
  await page.unroute('**/api/v1/**');
  await page.route('**/api/v1/admin/kyc/submissions**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/kyc/documents**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/bank-accounts**', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.route('**/api/v1/admin/withdrawals**', route => route.fulfill({ json: ok({ items: [
    { id: 91, currency_code: 'NGN', amount_minor: 250000, display_name: 'Pending Payout Customer', status: 'pending_review', bank_name: 'Test Bank', account_name: 'Pending Owner', account_number_last4: '9090' },
    { id: 92, currency_code: 'NGN', amount_minor: 500000, display_name: 'Approved Payout Customer', status: 'approved', bank_name: 'Test Bank', account_name: 'Approved Owner', account_number_last4: '8080' },
    { id: 93, currency_code: 'NGN', amount_minor: 750000, display_name: 'Paid Payout Customer', status: 'paid', bank_name: 'Test Bank', account_name: 'Paid Owner', account_number_last4: '7070', payout_reference: 'BANK-PAID-93' }
  ] }) }));
  await page.route('**/api/v1/admin/treasury/reconciliation', route => route.fulfill({ json: ok({ items: [] }) }));
  await page.goto('/admin/compliance.html');
  const pending = page.locator('#withdrawal-queue .row').filter({ hasText: 'Pending Payout Customer' });
  const approved = page.locator('#withdrawal-queue .row').filter({ hasText: 'Approved Payout Customer' });
  const paid = page.locator('#withdrawal-queue .row').filter({ hasText: 'Paid Payout Customer' });
  await expect(pending.getByRole('button', { name: 'Approve' })).toBeVisible();
  await expect(pending.getByRole('button', { name: 'Reject' })).toBeVisible();
  await expect(pending.getByRole('button', { name: 'Mark paid' })).toHaveCount(0);
  await expect(approved.getByRole('button', { name: 'Mark paid' })).toBeVisible();
  await expect(approved.getByRole('button', { name: 'Approve' })).toHaveCount(0);
  await expect(paid.getByRole('button')).toHaveCount(0);
});
