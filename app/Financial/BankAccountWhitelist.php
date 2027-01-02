<?php
declare(strict_types=1);

namespace Exqpay\Financial;

use PDO;
use RuntimeException;

final class BankAccountWhitelist
{
    public function __construct(private PDO $db) {}

    /**
     * Resolve a destination only when it belongs to this customer and is
     * active, ownership-verified, explicitly whitelisted, and currency-matched.
     *
     * @return array{id:int,bank_name:string,account_name:string,account_number_last4:string,currency_code:string}
     */
    public function requireEligibleDestination(int $customerId, int $bankAccountId, string $currency): array
    {
        if ($customerId < 1 || $bankAccountId < 1 || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new RuntimeException('Invalid withdrawal destination.');
        }

        $query = $this->db->prepare(
            "SELECT id, bank_name, account_name, account_number_last4, currency_code
             FROM customer_bank_accounts
             WHERE id=:bank_id AND customer_id=:customer_id AND currency_code=:currency
               AND is_active=1 AND ownership_status='verified' AND whitelist_status='whitelisted'
             LIMIT 1 FOR UPDATE"
        );
        $query->execute(['bank_id' => $bankAccountId, 'customer_id' => $customerId, 'currency' => $currency]);
        $account = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($account)) {
            throw new BankAccountNotWhitelistedException(
                'Withdrawals are permitted only to an active, verified bank account on your whitelist.'
            );
        }

        return [
            'id' => (int) $account['id'],
            'bank_name' => (string) $account['bank_name'],
            'account_name' => (string) $account['account_name'],
            'account_number_last4' => (string) $account['account_number_last4'],
            'currency_code' => (string) $account['currency_code'],
        ];
    }
}
