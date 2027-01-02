<?php
declare(strict_types=1);
namespace Exqpay\Financial;

use PDO;
use RuntimeException;
use Exqpay\Compliance\KycEligibility;

final class WithdrawalService
{
    public function __construct(private PDO $db,private KycEligibility $kyc,private BankAccountWhitelist $whitelist){}

    public function request(int $customerId,int $bankId,int $amount,string $currency,string $idempotencyKey,string $note=''):array
    {
        if($amount<1||!preg_match('/^[A-Z]{3}$/D',$currency)||!preg_match('/^[A-Za-z0-9._:-]{16,120}$/D',$idempotencyKey)||strlen($note)>500)throw new RuntimeException('Invalid withdrawal request.');
        $existing=$this->db->prepare('SELECT id,public_reference,status,amount_minor,currency_code,bank_account_id FROM withdrawal_requests WHERE customer_id=:customer AND idempotency_key=:key LIMIT 1');
        $existing->execute(['customer'=>$customerId,'key'=>$idempotencyKey]);
        $prior=$existing->fetch(PDO::FETCH_ASSOC);
        if($prior){
            if((int)$prior['amount_minor']!==$amount||(string)$prior['currency_code']!==$currency||(int)$prior['bank_account_id']!==$bankId)throw new RuntimeException('This idempotency key was already used for a different withdrawal request.');
            return ['id'=>(int)$prior['id'],'reference'=>$prior['public_reference'],'status'=>$prior['status'],'amount_minor'=>(int)$prior['amount_minor'],'currency_code'=>$prior['currency_code']];
        }
        $this->db->beginTransaction();try{
            $this->kyc->assertCustomerEligible($customerId,'withdrawal');
            $beneficiary=$this->whitelist->requireEligibleDestination($customerId,$bankId,$currency);
            $q=$this->db->prepare('SELECT id,balance_minor,reserved_minor FROM financial_accounts WHERE customer_id=:customer AND currency_code=:currency FOR UPDATE');$q->execute(['customer'=>$customerId,'currency'=>$currency]);$account=$q->fetch(PDO::FETCH_ASSOC);
            if(!$account)throw new RuntimeException('No funded account is available for this currency.');
            if((int)$account['balance_minor']-(int)$account['reserved_minor']<$amount)throw new RuntimeException('Insufficient available balance.');
            $ref=$this->ulid();$ins=$this->db->prepare("INSERT INTO withdrawal_requests(public_reference,idempotency_key,customer_id,financial_account_id,bank_account_id,amount_minor,currency_code,status,customer_note,created_at,updated_at) VALUES(:ref,:key,:customer,:account,:bank,:amount,:currency,'pending_review',:note,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
            $ins->execute(['ref'=>$ref,'key'=>$idempotencyKey,'customer'=>$customerId,'account'=>$account['id'],'bank'=>$beneficiary['id'],'amount'=>$amount,'currency'=>$currency,'note'=>$note?:null]);$id=(int)$this->db->lastInsertId();
            $this->db->prepare('UPDATE financial_accounts SET reserved_minor=reserved_minor+:amount,updated_at=UTC_TIMESTAMP(6) WHERE id=:id')->execute(['amount'=>$amount,'id'=>$account['id']]);
            $this->ledger('withdrawal_reserve',(int)$account['id'],$amount,$currency,'withdrawal:'.$ref.':reserve','Reserve for withdrawal '.$ref,'customer_available','customer_reserved');
            $this->event($id,'customer',$customerId,'requested',null);$this->db->commit();return ['id'=>$id,'reference'=>$ref,'status'=>'pending_review','amount_minor'=>$amount,'currency_code'=>$currency,'beneficiary'=>$beneficiary];
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    public function review(int $id,int $adminId,string $decision,string $reason=''):void
    {
        if(!in_array($decision,['approve','reject'],true)||($decision==='reject'&&trim($reason)===''))throw new RuntimeException('A valid withdrawal decision and reason are required.');
        $this->db->beginTransaction();try{
            $q=$this->db->prepare('SELECT * FROM withdrawal_requests WHERE id=:id FOR UPDATE');$q->execute(['id'=>$id]);$w=$q->fetch(PDO::FETCH_ASSOC);
            if(!$w||$w['status']!=='pending_review')throw new RuntimeException('Withdrawal is no longer pending review.');
            if($decision==='approve'){
                // Approval leaves the funds reserved for a payable instruction. It does not claim that a bank transfer has occurred.
                $this->db->prepare("UPDATE withdrawal_requests SET status='approved',reviewed_by=:admin,reviewed_at=UTC_TIMESTAMP(6),updated_at=UTC_TIMESTAMP(6) WHERE id=:id")->execute(['admin'=>$adminId,'id'=>$id]);
                $this->event($id,'admin',$adminId,'approved',$reason);
            }else{
                $this->db->prepare("UPDATE financial_accounts SET reserved_minor=reserved_minor-:debit_amount,updated_at=UTC_TIMESTAMP(6) WHERE id=:account AND reserved_minor>=:min_reserved")->execute(['debit_amount'=>$w['amount_minor'],'account'=>$w['financial_account_id'],'min_reserved'=>$w['amount_minor']]);
                $this->ledger('withdrawal_release',(int)$w['financial_account_id'],(int)$w['amount_minor'],$w['currency_code'],'withdrawal:'.$w['public_reference'].':release','Release rejected withdrawal '.$w['public_reference'],'customer_reserved','customer_available');
                $this->db->prepare("UPDATE withdrawal_requests SET status='rejected',reviewed_by=:admin,reviewed_at=UTC_TIMESTAMP(6),review_reason=:reason,updated_at=UTC_TIMESTAMP(6) WHERE id=:id")->execute(['admin'=>$adminId,'reason'=>$reason,'id'=>$id]);
                $this->event($id,'admin',$adminId,'rejected',$reason);
            }
            $this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    public function markPaid(int $id,int $adminId,string $reference):void
    {
        if(trim($reference)===''||strlen($reference)>160)throw new RuntimeException('A bank transfer reference is required.');
        $this->db->beginTransaction();try{$q=$this->db->prepare("SELECT * FROM withdrawal_requests WHERE id=:id FOR UPDATE");$q->execute(['id'=>$id]);$w=$q->fetch(PDO::FETCH_ASSOC);if(!$w||$w['status']!=='approved')throw new RuntimeException('Only approved withdrawals can be marked paid.');
            $settle=$this->db->prepare('UPDATE financial_accounts SET balance_minor=balance_minor-:balance_amount,reserved_minor=reserved_minor-:reserve_amount,updated_at=UTC_TIMESTAMP(6) WHERE id=:account AND balance_minor>=:min_balance AND reserved_minor>=:min_reserved');$settle->execute(['balance_amount'=>$w['amount_minor'],'reserve_amount'=>$w['amount_minor'],'account'=>$w['financial_account_id'],'min_balance'=>$w['amount_minor'],'min_reserved'=>$w['amount_minor']]);if($settle->rowCount()!==1)throw new RuntimeException('The reserved funds could not be settled.');
            $this->ledger('withdrawal_settlement',(int)$w['financial_account_id'],(int)$w['amount_minor'],$w['currency_code'],'withdrawal:'.$w['public_reference'].':settle','Settle withdrawal '.$w['public_reference'].' bank ref '.$reference,'customer_reserved','treasury_cash');
            $this->db->prepare("UPDATE withdrawal_requests SET status='paid',payout_reference=:reference,updated_at=UTC_TIMESTAMP(6) WHERE id=:id")->execute(['reference'=>$reference,'id'=>$id]);$this->event($id,'admin',$adminId,'marked_paid',$reference);$this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function customerHistory(int $customerId):array{$q=$this->db->prepare('SELECT w.id,w.public_reference,w.amount_minor,w.fee_minor,w.currency_code,w.status,w.created_at,b.bank_name,b.account_name,b.account_number_last4 FROM withdrawal_requests w JOIN customer_bank_accounts b ON b.id=w.bank_account_id WHERE w.customer_id=:id ORDER BY w.created_at DESC LIMIT 100');$q->execute(['id'=>$customerId]);return $q->fetchAll(PDO::FETCH_ASSOC);}
    public function queue(string $status='pending_review'):array{$where=$status==='all'?'':'WHERE w.status=:status';$q=$this->db->prepare("SELECT w.*,c.email,c.display_name,b.bank_name,b.account_name,b.account_number_last4 FROM withdrawal_requests w JOIN customers c ON c.id=w.customer_id JOIN customer_bank_accounts b ON b.id=w.bank_account_id {$where} ORDER BY w.created_at LIMIT 200");$q->execute($status==='all'?[]:['status'=>$status]);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function ledger(string $type,int $account,int $amount,string $currency,string $key,string $description,string $debitCode,string $creditCode):void
    {
        $this->db->prepare("INSERT INTO ledger_transactions(public_reference,transaction_type,status,idempotency_key,description,created_at) VALUES(:ref,:type,'posted',:key,:description,UTC_TIMESTAMP(6))")->execute(['ref'=>$this->ulid(),'type'=>$type,'key'=>$key,'description'=>$description]);
        $tx=(int)$this->db->lastInsertId();
        $entry=$this->db->prepare("INSERT INTO ledger_entries(transaction_id,account_id,ledger_account_code,entry_type,amount_minor,currency_code,created_at) VALUES(:tx,:account,:code,:side,:amount,:currency,UTC_TIMESTAMP(6))");
        $entry->execute(['tx'=>$tx,'account'=>$account,'code'=>$debitCode,'side'=>'debit','amount'=>$amount,'currency'=>$currency]);
        $creditAccount=$creditCode==='treasury_cash'?null:$account;
        $entry->execute(['tx'=>$tx,'account'=>$creditAccount,'code'=>$creditCode,'side'=>'credit','amount'=>$amount,'currency'=>$currency]);
    }
    private function event(int $id,string $actor,int $actorId,string $event,?string $reason):void{$this->db->prepare('INSERT INTO withdrawal_events(withdrawal_id,actor_type,actor_id,event_type,reason,created_at) VALUES(:id,:actor,:actor_id,:event,:reason,UTC_TIMESTAMP(6))')->execute(['id'=>$id,'actor'=>$actor,'actor_id'=>$actorId,'event'=>$event,'reason'=>$reason]);}
    private function ulid():string{$time=(int)(microtime(true)*1000);$bytes=pack('J',$time).random_bytes(10);$alphabet='0123456789ABCDEFGHJKMNPQRSTVWXYZ';$bits='';foreach(str_split($bytes) as $b)$bits.=str_pad(decbin(ord($b)),8,'0',STR_PAD_LEFT);$out='';for($i=0;$i<26;$i++)$out.=$alphabet[bindec(str_pad(substr($bits,$i*5,5),5,'0'))];return substr($out,0,26);}
}
