<?php
declare(strict_types=1);
namespace Exqpay\Financial;
use PDO;
use RuntimeException;
final class FundingService
{
    public function __construct(private PDO $db){}
    /** Called only after an authenticated funding rail confirms cleared funds. */
    public function creditConfirmed(int $customerId,int $amountMinor,string $currency,string $source,string $idempotencyKey):array
    {
        if($customerId<1||$amountMinor<1||!preg_match('/^[A-Z]{3}$/D',$currency)||!preg_match('/^[A-Za-z0-9._:-]{8,160}$/D',$source)||!preg_match('/^[A-Za-z0-9._:-]{16,110}$/D',$idempotencyKey))throw new RuntimeException('Invalid funding confirmation.');
        $this->db->beginTransaction();
        try{
            $prior=$this->db->prepare('SELECT id,amount_minor,currency_code,source_reference FROM financial_funding_events WHERE idempotency_key=:key FOR UPDATE');$prior->execute(['key'=>$idempotencyKey]);$old=$prior->fetch(PDO::FETCH_ASSOC);
            if($old){if((int)$old['amount_minor']!==$amountMinor||$old['currency_code']!==$currency||$old['source_reference']!==$source)throw new RuntimeException('Funding idempotency key was reused with different details.');$this->db->commit();return ['funding_id'=>(int)$old['id'],'status'=>'already_posted'];}
            $this->db->prepare('INSERT INTO financial_accounts(customer_id,currency_code,balance_minor,reserved_minor,created_at,updated_at) VALUES(:customer,:currency,0,0,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)')->execute(['customer'=>$customerId,'currency'=>$currency]);
            $account=$this->db->prepare('SELECT id FROM financial_accounts WHERE customer_id=:customer AND currency_code=:currency FOR UPDATE');$account->execute(['customer'=>$customerId,'currency'=>$currency]);$accountId=(int)$account->fetchColumn();
            $this->db->prepare('UPDATE financial_accounts SET balance_minor=balance_minor+:amount,updated_at=UTC_TIMESTAMP(6) WHERE id=:id')->execute(['amount'=>$amountMinor,'id'=>$accountId]);
            $ref=$this->ulid();
            $this->db->prepare("INSERT INTO ledger_transactions(public_reference,transaction_type,status,idempotency_key,description,created_at) VALUES(:ref,'credit','posted',:key,:description,UTC_TIMESTAMP(6))")->execute(['ref'=>$ref,'key'=>'funding:'.$idempotencyKey,'description'=>'Confirmed customer funding '.$source]);
            $tx=(int)$this->db->lastInsertId();
            $entry=$this->db->prepare('INSERT INTO ledger_entries(transaction_id,account_id,ledger_account_code,entry_type,amount_minor,currency_code,created_at) VALUES(:tx,:account,:code,:side,:amount,:currency,UTC_TIMESTAMP(6))');
            $entry->execute(['tx'=>$tx,'account'=>null,'code'=>'treasury_cash','side'=>'debit','amount'=>$amountMinor,'currency'=>$currency]);
            $entry->execute(['tx'=>$tx,'account'=>$accountId,'code'=>'customer_available','side'=>'credit','amount'=>$amountMinor,'currency'=>$currency]);
            $this->db->prepare('INSERT INTO financial_funding_events(customer_id,financial_account_id,source_reference,idempotency_key,ledger_transaction_id,amount_minor,currency_code,status,confirmed_at,created_at) VALUES(:customer,:account,:source,:key,:tx,:amount,:currency,\'posted\',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))')->execute(['customer'=>$customerId,'account'=>$accountId,'source'=>$source,'key'=>$idempotencyKey,'tx'=>$tx,'amount'=>$amountMinor,'currency'=>$currency]);
            $id=(int)$this->db->lastInsertId();$this->db->commit();return ['funding_id'=>$id,'status'=>'posted','amount_minor'=>$amountMinor,'currency_code'=>$currency];
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function customerAccounts(int $customerId):array
    {
        $q=$this->db->prepare('SELECT currency_code,balance_minor,reserved_minor,(balance_minor-reserved_minor) AS available_minor FROM financial_accounts WHERE customer_id=:customer ORDER BY currency_code');
        $q->execute(['customer'=>$customerId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private function ulid():string{$bytes=pack('J',(int)(microtime(true)*1000)).random_bytes(10);$alphabet='0123456789ABCDEFGHJKMNPQRSTVWXYZ';$bits='';foreach(str_split($bytes) as $b)$bits.=str_pad(decbin(ord($b)),8,'0',STR_PAD_LEFT);$out='';for($i=0;$i<26;$i++)$out.=$alphabet[bindec(str_pad(substr($bits,$i*5,5),5,'0'))];return substr($out,0,26);}
}
