<?php
declare(strict_types=1);
namespace Exqpay\Financial;
use RuntimeException;
final class HttpBankVerificationProvider implements BankVerificationProvider
{
    public function __construct(private string $endpoint,private string $token,private int $timeout=12){}
    public static function fromEnvironment(): ?self
    {
        $endpoint=trim((string)(getenv('BANK_VERIFICATION_API_URL')?:''));$token=trim((string)(getenv('BANK_VERIFICATION_API_TOKEN')?:''));
        if($endpoint===''&&$token==='')return null;
        if(!filter_var($endpoint,FILTER_VALIDATE_URL)||parse_url($endpoint,PHP_URL_SCHEME)!=='https'||$token==='')throw new RuntimeException('Bank verification provider configuration is incomplete or insecure.');
        return new self($endpoint,$token);
    }
    public function verify(string $countryCode,string $currencyCode,string $bankCode,string $accountNumber):array
    {
        $body=json_encode(['country_code'=>$countryCode,'currency_code'=>$currencyCode,'bank_code'=>$bankCode,'account_number'=>$accountNumber],JSON_THROW_ON_ERROR);
        $ch=curl_init($this->endpoint);if($ch===false)throw new RuntimeException('Bank verification provider could not be initialized.');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$this->token,'Content-Type: application/json','Accept: application/json'],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>$this->timeout,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
        $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$error=curl_error($ch);curl_close($ch);
        if(!is_string($raw)||$status<200||$status>=300)throw new RuntimeException('Bank account name enquiry is temporarily unavailable.');
        try{$data=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new RuntimeException('Bank verification provider returned an invalid response.');}
        $name=trim((string)($data['data']['account_name']??''));$reference=trim((string)($data['data']['reference']??''));
        if($name===''||$reference==='')throw new RuntimeException('Bank verification provider did not confirm account ownership.');
        return ['account_name'=>substr($name,0,160),'reference'=>substr($reference,0,160)];
    }
}
