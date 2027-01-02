<?php
declare(strict_types=1);
namespace Exqpay\Financial;
interface BankVerificationProvider
{
    /** @return array{account_name:string,reference:string} */
    public function verify(string $countryCode,string $currencyCode,string $bankCode,string $accountNumber): array;
}
