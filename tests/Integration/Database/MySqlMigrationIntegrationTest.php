<?php
declare(strict_types=1);

namespace Exqpay\Tests\Integration\Database;

use Exqpay\Database\Connection;
use Exqpay\Database\MigrationRunner;
use Exqpay\Auth\Customer\OAuth\PdoOAuthStateStore;
use Exqpay\Compliance\KycEligibility;
use Exqpay\Compliance\KycRequiredException;
use Exqpay\Financial\BankAccountWhitelist;
use Exqpay\Financial\BankAccountNotWhitelistedException;
use Exqpay\Security\Mfa\SecretCipher;
use Exqpay\Security\Principal;
use Exqpay\Security\SessionStore;
use Exqpay\Security\SessionToken;
use Exqpay\Security\StepUpGuard;
use PDO;
use PHPUnit\Framework\TestCase;

final class MySqlMigrationIntegrationTest extends TestCase
{
    private static ?PDO $db = null;

    public static function setUpBeforeClass(): void
    {
        if (getenv('EXQPAY_MYSQL_INTEGRATION') !== '1') {
            self::markTestSkipped('MySQL integration tests are enabled in the CI MySQL service.');
        }
        if (getenv('DB_NAME') !== 'exqpay_v2_test') {
            self::fail('Integration tests are restricted to the disposable exqpay_v2_test database.');
        }
        self::$db = Connection::fromEnvironment();
    }

    public function testMigrationsApplyInOrderAndAreRecordedWithChecksums(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $firstRun = $runner->migrate();

        self::assertSame([
            '0001_identity_security_foundation.sql',
            '0002_authentication_challenges.sql',
            '0003_customer_oauth_identity.sql',
            '0004_customer_oauth_account_linking.sql',
            '0005_customer_kyc_lifecycle.sql',
            '0006_customer_bank_whitelist.sql',
            '0007_kyc_bank_withdrawal_workflows.sql',
            '0008_withdrawal_idempotency.sql',
            '0009_kyc_customer_audit_actors.sql',
            '0010_withdrawal_payout_reference.sql',
            '0011_ledger_chart_of_accounts.sql',
            '0012_operational_compliance_funding_reconciliation.sql',
            '0013_treasury_payout_reconciliation.sql',
            '0014_kyc_document_legal_holds.sql',
        ], $firstRun);

        $rows = self::$db->query('SELECT migration, checksum FROM schema_migrations ORDER BY migration')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(14, $rows);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $rows[0]['checksum']);
        self::assertSame([], $runner->migrate());

        foreach (['customers', 'admins', 'customer_sessions', 'admin_sessions', 'mfa_methods', 'mfa_recovery_codes', 'auth_challenges', 'security_events', 'customer_oauth_identities', 'customer_oauth_states', 'customer_kyc_submissions', 'customer_kyc_documents', 'customer_kyc_review_events', 'customer_bank_accounts', 'customer_bank_account_events', 'customer_withdrawal_destinations', 'financial_accounts', 'ledger_transactions', 'ledger_entries', 'ledger_accounts', 'withdrawal_requests', 'withdrawal_events', 'kyc_document_lifecycle_events', 'financial_funding_events', 'treasury_statement_lines'] as $table) {
            $statement = self::$db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=:table');
            $statement->execute(['table' => $table]);
            self::assertSame(1, (int) $statement->fetchColumn(), "Expected table {$table} to exist.");
        }
    }


    public function testCustomerOAuthStateIsConsumedOnceAndVerifierIsRecovered(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $store = new PdoOAuthStateStore(self::$db, new SecretCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $state = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $nonce = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $redirect = 'https://exqpay.example/api/v1/auth/customer/google/callback';
        $store->create('google', $state, $nonce, $verifier, $redirect);
        $context = $store->consume('google', $state);
        self::assertIsArray($context);
        self::assertSame(hash('sha256', $nonce, true), $context['nonce_hash']);
        self::assertSame($verifier, $context['code_verifier']);
        self::assertSame($redirect, $context['redirect_uri']);
        self::assertSame('login', $context['purpose']);
        self::assertNull($context['customer_id']);
        self::assertNull($store->consume('google', $state));
    }

    public function testOAuthLinkStateIsBoundToCustomerAndConsumedOnce(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $customerId = $this->createCustomer();
        $store = new PdoOAuthStateStore(self::$db, new SecretCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $state = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $nonce = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $redirect = 'https://exqpay.example/api/v1/auth/customer/google/link/callback';
        $store->create('google', $state, $nonce, $verifier, $redirect, 600, 'link', $customerId);
        $context = $store->consume('google', $state);
        self::assertIsArray($context);
        self::assertSame('link', $context['purpose']);
        self::assertSame($customerId, $context['customer_id']);
        self::assertNull($store->consume('google', $state));
        $this->deleteCustomer($customerId);
    }

    public function testDatabaseUniquenessConstraintsProtectConcurrentGoogleIdentityLinks(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $first = $this->createCustomer();
        $second = $this->createCustomer();
        $insert = self::$db->prepare("INSERT INTO customer_oauth_identities (customer_id,provider,provider_subject,provider_email,email_verified,created_at) VALUES (:customer,'google',:subject,'verified@example.test',1,UTC_TIMESTAMP(6))");
        $subject = 'shared-subject-' . bin2hex(random_bytes(8));
        $insert->execute(['customer' => $first, 'subject' => $subject]);
        try {
            $insert->execute(['customer' => $second, 'subject' => $subject]);
            self::fail('A Google subject must never be linked to two customers.');
        } catch (\PDOException) {
            self::assertTrue(true);
        }
        try {
            $insert->execute(['customer' => $first, 'subject' => 'different-subject-' . bin2hex(random_bytes(8))]);
            self::fail('A customer must not have two identities for the same provider.');
        } catch (\PDOException) {
            self::assertTrue(true);
        }
        self::assertSame(1, (int) self::$db->query("SELECT COUNT(*) FROM customer_oauth_identities WHERE customer_id={$first} AND provider='google'")->fetchColumn());
        self::$db->prepare('DELETE FROM customer_oauth_identities WHERE customer_id IN (:first,:second)')->execute(['first'=>$first,'second'=>$second]);
        $this->deleteCustomer($first);
        $this->deleteCustomer($second);
    }



    public function testRevokedBankBeneficiaryCannotBeRestored(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $customerId = $this->createCustomer();
        $admin = self::$db->prepare("INSERT INTO admins(public_id,username,email,password_hash,status,mfa_required,created_at,updated_at) VALUES(:public,:username,:email,'test-hash','active',1,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $suffix = bin2hex(random_bytes(5));
        $admin->execute(['public'=>strtoupper(substr(bin2hex(random_bytes(16)),0,26)),'username'=>'beneficiary-'.$suffix,'email'=>'beneficiary-'.$suffix.'@example.test']);
        $adminId = (int) self::$db->lastInsertId();
        $oldKey = getenv('BANK_ACCOUNT_FINGERPRINT_KEY');
        putenv('BANK_ACCOUNT_FINGERPRINT_KEY='.bin2hex(random_bytes(32)));
        $bankId = 0;
        try {
            $workflow = new \Exqpay\Financial\BankBeneficiaryWorkflow(self::$db,new SecretCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
            $bankId = $workflow->add($customerId,[
                'country_code'=>'NG','currency_code'=>'NGN','bank_name'=>'Test Bank','bank_code'=>'001',
                'account_number'=>'0123456789','account_name'=>'Test Customer',
            ]);
            $workflow->verifyOwnership($bankId,$adminId,true,'Independent account ownership check');
            $workflow->whitelist($bankId,$adminId,'whitelist','Approved after independent ownership check');
            $workflow->whitelist($bankId,$adminId,'revoke','Beneficiary access permanently revoked');
            try {
                $workflow->verifyOwnership($bankId,$adminId,true,'Attempt to restore revoked beneficiary');
                self::fail('A revoked beneficiary must not be restored.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('revoked',$e->getMessage());
            }
            self::assertSame('revoked',(string)self::$db->query('SELECT whitelist_status FROM customer_bank_accounts WHERE id='.(int)$bankId)->fetchColumn());
        } finally {
            if ($oldKey === false) putenv('BANK_ACCOUNT_FINGERPRINT_KEY');
            else putenv('BANK_ACCOUNT_FINGERPRINT_KEY='.$oldKey);
            if ($bankId > 0) {
                self::$db->prepare('DELETE FROM customer_bank_account_events WHERE bank_account_id=:id')->execute(['id'=>$bankId]);
                self::$db->prepare('DELETE FROM customer_bank_accounts WHERE id=:id')->execute(['id'=>$bankId]);
            }
            $this->deleteCustomer($customerId);
            self::$db->prepare('DELETE FROM admins WHERE id=:id')->execute(['id'=>$adminId]);
        }
    }

    public function testWithdrawalReservationRejectionSettlementAndIdempotencyAreAtomic(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $customerId = $this->createCustomer();
        $adminPublic = strtoupper(substr(bin2hex(random_bytes(16)), 0, 26));
        $adminEmail = 'withdrawal-admin-' . bin2hex(random_bytes(6)) . '@example.test';
        $admin = self::$db->prepare("INSERT INTO admins(public_id,username,email,password_hash,status,mfa_required,created_at,updated_at) VALUES(:public,:username,:email,'test-hash','active',1,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $admin->execute(['public'=>$adminPublic,'username'=>'withdrawal-' . bin2hex(random_bytes(4)),'email'=>$adminEmail]);
        $adminId = (int) self::$db->lastInsertId();
        self::$db->prepare("UPDATE customers SET kyc_status='approved',kyc_level='standard' WHERE id=:id")->execute(['id'=>$customerId]);
        $cipher = new SecretCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $bank = self::$db->prepare("INSERT INTO customer_bank_accounts(customer_id,public_id,country_code,currency_code,bank_code,bank_name,account_number_ciphertext,account_number_fingerprint,account_number_last4,account_name,ownership_status,whitelist_status,verification_method,verified_at,whitelisted_at,whitelisted_by,created_at,updated_at) VALUES(:customer,:public,'NG','NGN','001','Test Bank',:cipher,:fingerprint,'1234','Test Customer','verified','whitelisted','manual_review',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),:admin,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $bank->execute(['customer'=>$customerId,'public'=>strtoupper(substr(bin2hex(random_bytes(16)),0,26)),'cipher'=>$cipher->encrypt('0123456789'),'fingerprint'=>random_bytes(32),'admin'=>$adminId]);
        $bankId=(int)self::$db->lastInsertId();
        $account=self::$db->prepare('INSERT INTO financial_accounts(customer_id,currency_code,balance_minor,reserved_minor,created_at,updated_at) VALUES(:customer,\'NGN\',50000,0,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))');
        $account->execute(['customer'=>$customerId]);
        $service=new \Exqpay\Financial\WithdrawalService(self::$db,new KycEligibility(self::$db,true,'standard'),new BankAccountWhitelist(self::$db));
        try {
            $first=$service->request($customerId,$bankId,10000,'NGN','withdrawal-test-idempotency-0001');
            $again=$service->request($customerId,$bankId,10000,'NGN','withdrawal-test-idempotency-0001');
            self::assertSame($first['id'],$again['id']);
            self::assertSame(10000,(int)self::$db->query('SELECT reserved_minor FROM financial_accounts WHERE customer_id='.$customerId)->fetchColumn());
            self::assertSame(2,(int)self::$db->query("SELECT COUNT(*) FROM ledger_entries le JOIN ledger_transactions lt ON lt.id=le.transaction_id WHERE lt.idempotency_key='withdrawal:".$first['reference'].":reserve'")->fetchColumn());
            $service->review($first['id'],$adminId,'reject','Integration test rejection');
            self::assertSame(0,(int)self::$db->query('SELECT reserved_minor FROM financial_accounts WHERE customer_id='.$customerId)->fetchColumn());
            $second=$service->request($customerId,$bankId,10000,'NGN','withdrawal-test-idempotency-0002');
            $service->review($second['id'],$adminId,'approve');
            $service->markPaid($second['id'],$adminId,'BANK-REF-INTEGRATION-001');
            $balances=self::$db->query('SELECT balance_minor,reserved_minor FROM financial_accounts WHERE customer_id='.$customerId)->fetch(PDO::FETCH_ASSOC);
            self::assertSame(40000,(int)$balances['balance_minor']);
            self::assertSame(0,(int)$balances['reserved_minor']);
            self::assertSame(8,(int)self::$db->query("SELECT COUNT(*) FROM ledger_entries le JOIN ledger_transactions lt ON lt.id=le.transaction_id WHERE lt.idempotency_key LIKE 'withdrawal:%' AND lt.idempotency_key LIKE '%".$first['reference']."%' OR lt.idempotency_key LIKE '%".$second['reference']."%'")->fetchColumn());
            self::assertSame('BANK-REF-INTEGRATION-001',(string)self::$db->query("SELECT payout_reference FROM withdrawal_requests WHERE id=".(int)$second['id'])->fetchColumn());
            $unbalanced=(int)self::$db->query("SELECT COUNT(*) FROM (SELECT le.transaction_id,COUNT(*) entries,SUM(CASE WHEN le.entry_type='debit' THEN le.amount_minor ELSE -le.amount_minor END) net FROM ledger_entries le JOIN ledger_transactions lt ON lt.id=le.transaction_id WHERE lt.idempotency_key LIKE 'withdrawal:%' AND (lt.idempotency_key LIKE '%".$first['reference']."%' OR lt.idempotency_key LIKE '%".$second['reference']."%') GROUP BY le.transaction_id HAVING entries<>2 OR net<>0) journal_errors")->fetchColumn();
            self::assertSame(0,$unbalanced,'Every withdrawal journal must contain equal debit and credit entries.');
        } finally {
            self::$db->prepare('DELETE FROM withdrawal_events WHERE withdrawal_id IN (SELECT id FROM withdrawal_requests WHERE customer_id=:id)')->execute(['id'=>$customerId]);
            self::$db->prepare('DELETE FROM withdrawal_requests WHERE customer_id=:id')->execute(['id'=>$customerId]);
            self::$db->prepare('DELETE le FROM ledger_entries le JOIN ledger_transactions lt ON lt.id=le.transaction_id WHERE lt.idempotency_key LIKE "withdrawal:%"')->execute();
            self::$db->exec('DELETE FROM ledger_transactions WHERE id NOT IN (SELECT DISTINCT transaction_id FROM ledger_entries)');
            self::$db->prepare('DELETE FROM financial_accounts WHERE customer_id=:id')->execute(['id'=>$customerId]);
            self::$db->prepare('DELETE FROM customer_bank_account_events WHERE bank_account_id=:id')->execute(['id'=>$bankId]);
            self::$db->prepare('DELETE FROM customer_bank_accounts WHERE id=:id')->execute(['id'=>$bankId]);
            $this->deleteCustomer($customerId);
            self::$db->prepare('DELETE FROM admins WHERE id=:id')->execute(['id'=>$adminId]);
        }
    }

    private function createCustomer(): int
    {
        $public = strtoupper(substr(bin2hex(random_bytes(16)), 0, 26));
        $email = 'oauth-' . bin2hex(random_bytes(8)) . '@example.test';
        $insert = self::$db->prepare("INSERT INTO customers (public_id,email,email_normalized,display_name,status,created_at,updated_at) VALUES (:public,:email,:normalized,'OAuth test','active',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $insert->execute(['public'=>$public,'email'=>$email,'normalized'=>$email]);
        return (int) self::$db->lastInsertId();
    }

    private function deleteCustomer(int $id): void
    {
        // OAuth link-state rows intentionally retain their customer binding until expiry;
        // remove them explicitly during disposable integration-test cleanup.
        self::$db->prepare('DELETE FROM customer_oauth_states WHERE customer_id=:id')->execute(['id'=>$id]);
        self::$db->prepare('DELETE FROM customers WHERE id=:id')->execute(['id'=>$id]);
    }

    public function testSessionStepUpLifecycleCanBeMarkedAndRevoked(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $customerId = $this->createCustomer();
        $sessions = new SessionStore(self::$db, 1800);
        $token = SessionToken::issue();
        $expires = new \DateTimeImmutable('+1 hour');
        $sessions->create(new Principal('customer', $customerId), $token, $expires);
        $guard = new StepUpGuard(self::$db, 300);
        self::assertFalse($guard->hasRecentMfa('customer', $token));
        self::assertTrue($sessions->markMfaVerified('customer', $token, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
        self::assertTrue($guard->hasRecentMfa('customer', $token));
        $sessions->revoke('customer', $token);
        self::assertFalse($guard->hasRecentMfa('customer', $token));
        self::$db->prepare('DELETE FROM customer_sessions WHERE customer_id=:id')->execute(['id'=>$customerId]);
        $this->deleteCustomer($customerId);
    }


    public function testKycAndBankWhitelistGuardsRejectIneligibleCustomersAndDestinations(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $customerId = $this->createCustomer();
        $kyc = new KycEligibility(self::$db, true, 'standard');

        try {
            $kyc->assertCustomerEligible($customerId, 'withdrawal.create');
            self::fail('Unverified customers must be blocked.');
        } catch (KycRequiredException) {
            self::assertTrue(true);
        }

        self::$db->prepare("UPDATE customers SET kyc_status='approved',kyc_level='standard' WHERE id=:id")->execute(['id'=>$customerId]);
        $kyc->assertCustomerEligible($customerId, 'withdrawal.create');

        $insert = self::$db->prepare(
            "INSERT INTO customer_bank_accounts
             (customer_id,public_id,country_code,currency_code,bank_code,bank_name,account_number_ciphertext,
              account_number_fingerprint,account_number_last4,account_name,ownership_status,whitelist_status,
              verification_method,verified_at,whitelisted_at,created_at,updated_at)
             VALUES (:customer,:public,'NG','NGN','TEST001','Test Bank',:cipher,:fingerprint,'1234','Test Customer',
                     'verified','whitelisted','manual_review',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))"
        );
        $insert->bindValue(':customer', $customerId, PDO::PARAM_INT);
        $insert->bindValue(':public', strtoupper(substr(bin2hex(random_bytes(16)),0,26)));
        $insert->bindValue(':cipher', random_bytes(48), PDO::PARAM_LOB);
        $insert->bindValue(':fingerprint', hash('sha256', random_bytes(32), true), PDO::PARAM_LOB);
        $insert->execute();
        $bankId = (int) self::$db->lastInsertId();

        $guard = new BankAccountWhitelist(self::$db);
        $destination = $guard->requireEligibleDestination($customerId, $bankId, 'NGN');
        self::assertSame($bankId, $destination['id']);
        self::assertSame('1234', $destination['account_number_last4']);

        try {
            $guard->requireEligibleDestination($customerId + 1000000, $bankId, 'NGN');
            self::fail('A different customer must not use this bank account.');
        } catch (BankAccountNotWhitelistedException) {
            self::assertTrue(true);
        }
        try {
            $guard->requireEligibleDestination($customerId, $bankId, 'USD');
            self::fail('A currency-mismatched bank account must be rejected.');
        } catch (BankAccountNotWhitelistedException) {
            self::assertTrue(true);
        }

        self::$db->prepare('DELETE FROM customer_bank_accounts WHERE id=:id')->execute(['id'=>$bankId]);
        $this->deleteCustomer($customerId);
    }


    public function testConfirmedFundingIsIdempotentAndTreasuryStatementsReconcile(): void
    {
        $db = self::$db;
        $runner = new MigrationRunner($db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $customerId = $this->createCustomer();
        $source = 'settlement-' . bin2hex(random_bytes(8));
        $key = 'funding-' . bin2hex(random_bytes(12));
        $payoutReference = 'payout-' . bin2hex(random_bytes(8));
        $bankId = 0;
        $withdrawalId = 0;
        $service = new \Exqpay\Financial\FundingService($db);
        try {
            $first = $service->creditConfirmed($customerId, 250000, 'NGN', $source, $key);
            $second = $service->creditConfirmed($customerId, 250000, 'NGN', $source, $key);
            self::assertSame('posted', $first['status']);
            self::assertSame('already_posted', $second['status']);
            $balance = $db->prepare("SELECT balance_minor FROM financial_accounts WHERE customer_id=:customer AND currency_code='NGN'");
            $balance->execute(['customer'=>$customerId]);
            self::assertSame(250000, (int)$balance->fetchColumn());
            $reconciliation = new \Exqpay\Financial\TreasuryReconciliationService($db);
            self::assertSame('matched', $reconciliation->reconcileLine($source, 250000, 'NGN', gmdate('Y-m-d'))['status']);
            self::assertSame('mismatch', $reconciliation->reconcileLine($source, 249999, 'NGN', gmdate('Y-m-d'))['status']);
            $bank = $db->prepare("INSERT INTO customer_bank_accounts(customer_id,public_id,country_code,currency_code,bank_code,bank_name,account_number_ciphertext,account_number_fingerprint,account_number_last4,account_name,ownership_status,whitelist_status,verification_method,verified_at,whitelisted_at,created_at,updated_at) VALUES(:customer,:public,'NG','NGN','001','Test Bank',:cipher,:fingerprint,'6789','Test Customer','verified','whitelisted','manual_review',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
            $bank->execute(['customer'=>$customerId,'public'=>strtoupper(substr(bin2hex(random_bytes(16)),0,26)),'cipher'=>random_bytes(48),'fingerprint'=>random_bytes(32)]);
            $bankId=(int)$db->lastInsertId();
            $accountQuery=$db->prepare("SELECT id FROM financial_accounts WHERE customer_id=:customer AND currency_code='NGN'");$accountQuery->execute(['customer'=>$customerId]);$accountId=(int)$accountQuery->fetchColumn();
            $withdrawal=$db->prepare("INSERT INTO withdrawal_requests(public_reference,idempotency_key,customer_id,financial_account_id,bank_account_id,amount_minor,currency_code,status,payout_reference,created_at,updated_at) VALUES(:public,:key,:customer,:account,:bank,70000,'NGN','paid',:payout,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
            $withdrawal->execute(['public'=>strtoupper(substr(bin2hex(random_bytes(16)),0,26)),'key'=>'payout-key-'.bin2hex(random_bytes(10)),'customer'=>$customerId,'account'=>$accountId,'bank'=>$bankId,'payout'=>$payoutReference]);
            $withdrawalId=(int)$db->lastInsertId();
            self::assertSame('matched', $reconciliation->reconcileLine($payoutReference, 70000, 'NGN', gmdate('Y-m-d'))['status']);
            $summary = $reconciliation->summary();
            self::assertNotEmpty($summary);
        } finally {
            $db->prepare('DELETE FROM treasury_statement_lines WHERE source_reference IN (:source,:payout)')->execute(['source'=>$source,'payout'=>$payoutReference]);
            if($withdrawalId>0)$db->prepare('DELETE FROM withdrawal_requests WHERE id=:id')->execute(['id'=>$withdrawalId]);
            if($bankId>0)$db->prepare('DELETE FROM customer_bank_accounts WHERE id=:id')->execute(['id'=>$bankId]);
            $db->prepare('DELETE FROM financial_funding_events WHERE customer_id=:id')->execute(['id'=>$customerId]);
            $db->prepare('DELETE le FROM ledger_entries le JOIN ledger_transactions lt ON lt.id=le.transaction_id WHERE lt.idempotency_key=:key')->execute(['key'=>'funding:'.$key]);
            $db->prepare('DELETE FROM ledger_transactions WHERE idempotency_key=:key')->execute(['key'=>'funding:'.$key]);
            $db->prepare('DELETE FROM financial_accounts WHERE customer_id=:id')->execute(['id'=>$customerId]);
            $this->deleteCustomer($customerId);
        }
    }


    public function testBankProviderConfirmsOwnershipButDoesNotWhitelist(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $customerId = $this->createCustomer();
        $oldKey = getenv('BANK_ACCOUNT_FINGERPRINT_KEY');
        putenv('BANK_ACCOUNT_FINGERPRINT_KEY=' . bin2hex(random_bytes(32)));
        $bankId = 0;
        try {
            $provider = new class implements \Exqpay\Financial\BankVerificationProvider {
                public function verify(string $countryCode,string $currencyCode,string $bankCode,string $accountNumber): array
                {
                    if($countryCode!=='NG'||$currencyCode!=='NGN'||$accountNumber!=='0123456789')throw new \RuntimeException('Unexpected bank verification request.');
                    return ['account_name'=>'Verified Name','reference'=>'provider-ref-123'];
                }
            };
            $workflow = new \Exqpay\Financial\BankBeneficiaryWorkflow(self::$db,new SecretCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),$provider);
            $bankId = $workflow->add($customerId,['country_code'=>'NG','currency_code'=>'NGN','bank_name'=>'Test Bank','bank_code'=>'001','account_number'=>'0123456789','account_name'=>'Customer Supplied Name']);
            $row = self::$db->query('SELECT ownership_status,whitelist_status,verification_method,verification_reference,account_name FROM customer_bank_accounts WHERE id='.(int)$bankId)->fetch(PDO::FETCH_ASSOC);
            self::assertSame('verified',$row['ownership_status']);
            self::assertSame('pending',$row['whitelist_status']);
            self::assertSame('provider_lookup',$row['verification_method']);
            self::assertSame('provider-ref-123',$row['verification_reference']);
            self::assertSame('Verified Name',$row['account_name']);
        } finally {
            if ($oldKey === false) putenv('BANK_ACCOUNT_FINGERPRINT_KEY'); else putenv('BANK_ACCOUNT_FINGERPRINT_KEY='.$oldKey);
            if ($bankId > 0) {
                self::$db->prepare('DELETE FROM customer_bank_account_events WHERE bank_account_id=:id')->execute(['id'=>$bankId]);
                self::$db->prepare('DELETE FROM customer_bank_accounts WHERE id=:id')->execute(['id'=>$bankId]);
            }
            $this->deleteCustomer($customerId);
        }
    }

    public function testKycRetentionDeletesOnlyExpiredTerminalDocumentsAndAudits(): void
    {
        $runner = new MigrationRunner(self::$db, dirname(__DIR__, 3) . '/database/migrations');
        $runner->migrate();
        $customerId = $this->createCustomer();
        $root = sys_get_temp_dir() . '/exqpay-kyc-retention-' . bin2hex(random_bytes(6));
        mkdir($root,0700,true);
        $key = bin2hex(random_bytes(32)) . '.bin';
        file_put_contents($root . DIRECTORY_SEPARATOR . $key,'private test document');
        $submission = self::$db->prepare("INSERT INTO customer_kyc_submissions(customer_id,submission_number,status,legal_name,date_of_birth,country_code,residential_address,document_type,document_number_ciphertext,document_number_fingerprint,submitted_at,reviewed_at,decision_reason,created_at,updated_at) VALUES(:customer,1,'rejected','Test Person','1990-01-01','NG','Test Address','national_id',:cipher,:fingerprint,DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 400 DAY),DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 400 DAY),'Rejected',DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 400 DAY),UTC_TIMESTAMP(6))");
        $submission->execute(['customer'=>$customerId,'cipher'=>random_bytes(48),'fingerprint'=>random_bytes(32)]);
        $submissionId=(int)self::$db->lastInsertId();
        $document=self::$db->prepare('INSERT INTO customer_kyc_documents(submission_id,document_kind,storage_key,original_filename,detected_mime,byte_size,sha256,uploaded_at) VALUES(:submission,\'identity_front\',:key,\'id.pdf\',\'application/pdf\',20,:hash,DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 400 DAY))');
        $document->execute(['submission'=>$submissionId,'key'=>$key,'hash'=>hash('sha256','private test document',true)]);
        $documentId=(int)self::$db->lastInsertId();
        try {
            $storage = new \Exqpay\Compliance\PrivateDocumentStorage($root);
            $result = (new \Exqpay\Compliance\KycDocumentLifecycle(self::$db,$storage))->purgeExpired(365,10);
            self::assertSame(1,$result['deleted']);
            self::assertFileDoesNotExist($root . DIRECTORY_SEPARATOR . $key);
            $q=self::$db->prepare('SELECT deleted_at FROM customer_kyc_documents WHERE id=:id');$q->execute(['id'=>$documentId]);
            self::assertNotFalse($q->fetchColumn());
            self::assertSame(1,(int)self::$db->query('SELECT COUNT(*) FROM kyc_document_lifecycle_events WHERE document_id='.(int)$documentId)->fetchColumn());
        } finally {
            self::$db->prepare('DELETE FROM kyc_document_lifecycle_events WHERE document_id=:id')->execute(['id'=>$documentId]);
            self::$db->prepare('DELETE FROM customer_kyc_documents WHERE id=:id')->execute(['id'=>$documentId]);
            self::$db->prepare('DELETE FROM customer_kyc_submissions WHERE id=:id')->execute(['id'=>$submissionId]);
            $this->deleteCustomer($customerId);
            @rmdir($root);
        }
    }

    public function testMigrationRunnerRejectsModifiedAppliedMigration(): void
    {
        $directory = sys_get_temp_dir() . '/exqpay-migrations-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);
        try {
            file_put_contents($directory . '/0001_test.sql', 'CREATE TABLE migration_checksum_probe (id INT PRIMARY KEY);');
            $runner = new MigrationRunner(self::$db, $directory);
            self::assertSame(['0001_test.sql'], $runner->migrate());
            file_put_contents($directory . '/0001_test.sql', 'CREATE TABLE migration_checksum_probe (id BIGINT PRIMARY KEY);');
            $this->expectException(\RuntimeException::class);
            $runner->migrate();
        } finally {
            self::$db->exec('DROP TABLE IF EXISTS migration_checksum_probe');
            @rmdir($directory);
        }
    }
}
