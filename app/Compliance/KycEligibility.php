<?php
declare(strict_types=1);

namespace Exqpay\Compliance;

use PDO;
use RuntimeException;

final class KycEligibility
{
    private const LEVELS = ['none' => 0, 'basic' => 1, 'standard' => 2, 'enhanced' => 3];

    public function __construct(
        private PDO $db,
        private bool $required = true,
        private string $minimumLevel = 'standard'
    ) {
        if (!isset(self::LEVELS[$minimumLevel])) {
            throw new RuntimeException('Invalid minimum KYC level configuration.');
        }
    }

    public static function fromEnvironment(PDO $db): self
    {
        $required = filter_var(getenv('KYC_REQUIRED') === false ? 'true' : getenv('KYC_REQUIRED'), FILTER_VALIDATE_BOOLEAN);
        $minimumLevel = (string) (getenv('KYC_MINIMUM_LEVEL') ?: 'standard');
        return new self($db, $required, $minimumLevel);
    }

    public function assertCustomerEligible(int $customerId, string $action): void
    {
        if ($customerId < 1 || trim($action) === '') {
            throw new RuntimeException('A valid customer and action are required.');
        }

        $query = $this->db->prepare('SELECT status, kyc_status, kyc_level FROM customers WHERE id=:id LIMIT 1 FOR UPDATE');
        $query->execute(['id' => $customerId]);
        $customer = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($customer) || $customer['status'] !== 'active') {
            throw new RuntimeException('Customer account is not eligible.');
        }
        if (!$this->required) return;
        if ($customer['kyc_status'] !== 'approved'
            || !isset(self::LEVELS[$customer['kyc_level']])
            || self::LEVELS[$customer['kyc_level']] < self::LEVELS[$this->minimumLevel]) {
            throw new KycRequiredException('Complete the required identity verification before continuing.');
        }
    }
}
