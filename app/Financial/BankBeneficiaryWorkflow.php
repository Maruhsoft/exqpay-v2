<?php
declare(strict_types=1);
namespace Exqpay\Financial;

use PDO;
use RuntimeException;

final class BankBeneficiaryWorkflow
{
    public function __construct(private PDO $db,private \Exqpay\Security\Mfa\SecretCipher $cipher,private ?BankVerificationProvider $provider=null){}

    public function add(int $customerId,array $d):int
    {
        $country=strtoupper(trim((string)($d['country_code']??'')));$currency=strtoupper(trim((string)($d['currency_code']??'')));
        $bank=trim((string)($d['bank_name']??''));$code=trim((string)($d['bank_code']??''));$account=preg_replace('/\s+/','',(string)($d['account_number']??''));$name=trim((string)($d['account_name']??''));
        if(!preg_match('/^[A-Z]{2}$/D',$country)||!preg_match('/^[A-Z]{3}$/D',$currency)||$bank===''||strlen($bank)>160||$code===''||strlen($code)>40||!is_string($account)||!preg_match('/^[0-9]{8,20}$/D',$account)||$name===''||strlen($name)>160)throw new RuntimeException('Check the bank account details.');
        $fingerprint=hash_hmac('sha256',$country.'|'.$currency.'|'.$account,(string)getenv('BANK_ACCOUNT_FINGERPRINT_KEY'),true);
        $verified=null;
        if($this->provider!==null)$verified=$this->provider->verify($country,$currency,$code,$account);
        $ownership=$verified===null?'pending':'verified';
        $method=$verified===null?'manual_review':'provider_lookup';
        $storedName=$verified['account_name']??$name;
        $verificationReference=$verified['reference']??null;
        if(strlen((string)getenv('BANK_ACCOUNT_FINGERPRINT_KEY'))<32)throw new RuntimeException('BANK_ACCOUNT_FINGERPRINT_KEY must contain at least 32 random characters.');
        $this->db->beginTransaction();
        try{
            $s=$this->db->prepare("INSERT INTO customer_bank_accounts(customer_id,public_id,country_code,currency_code,bank_code,bank_name,account_number_ciphertext,account_number_fingerprint,account_number_last4,account_name,ownership_status,whitelist_status,verification_method,verification_reference,verified_at,created_at,updated_at) VALUES(:customer,:public,:country,:currency,:code,:bank,:cipher,:fingerprint,:last4,:name,:ownership,'pending',:method,:reference,IF(:verified=1,UTC_TIMESTAMP(6),NULL),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
            $s->execute(['customer'=>$customerId,'public'=>$this->ulid(),'country'=>$country,'currency'=>$currency,'code'=>$code,'bank'=>$bank,'cipher'=>$this->cipher->encrypt($account),'fingerprint'=>$fingerprint,'last4'=>substr($account,-4),'name'=>$storedName,'ownership'=>$ownership,'method'=>$method,'reference'=>$verificationReference,'verified'=>$verified===null?0:1]);
            $id=(int)$this->db->lastInsertId();
            $this->event($id,'customer',$customerId,'created',$verified===null?'Awaiting manual ownership verification.':'Bank provider confirmed the account name; administrator whitelist approval is still required.');
            $this->db->commit();return $id;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    public function customerAccounts(int $customerId):array{$q=$this->db->prepare('SELECT id,public_id,country_code,currency_code,bank_code,bank_name,account_number_last4,account_name,ownership_status,whitelist_status,verification_method,verification_reference,verified_at,whitelisted_at,blocked_reason,created_at FROM customer_bank_accounts WHERE customer_id=:id ORDER BY created_at DESC');$q->execute(['id'=>$customerId]);return $q->fetchAll(PDO::FETCH_ASSOC);}
    public function queue(string $status='pending'):array{$where=$status==='all'?'':'WHERE b.whitelist_status=:status';$q=$this->db->prepare("SELECT b.id,b.customer_id,b.country_code,b.currency_code,b.bank_code,b.bank_name,b.account_number_last4,b.account_name,b.ownership_status,b.whitelist_status,b.verification_method,b.created_at,c.email,c.display_name,c.kyc_status,ks.legal_name AS kyc_legal_name FROM customer_bank_accounts b JOIN customers c ON c.id=b.customer_id LEFT JOIN customer_kyc_submissions ks ON ks.id=(SELECT MAX(k2.id) FROM customer_kyc_submissions k2 WHERE k2.customer_id=c.id AND k2.status<>'superseded') {$where} ORDER BY b.created_at LIMIT 200");$q->execute($status==='all'?[]:['status'=>$status]);return $q->fetchAll(PDO::FETCH_ASSOC);}

    public function verifyOwnership(int $id,int $adminId,bool $verified,string $reason):void
    {
        if(trim($reason)===''||strlen($reason)>1000)throw new RuntimeException('A verification evidence reference or failure reason is required.');
        $this->db->beginTransaction();try{$q=$this->db->prepare('SELECT ownership_status,whitelist_status FROM customer_bank_accounts WHERE id=:id FOR UPDATE');$q->execute(['id'=>$id]);$existing=$q->fetch(PDO::FETCH_ASSOC);if(!$existing)throw new RuntimeException('Bank account not found.');if($existing['whitelist_status']==='revoked')throw new RuntimeException('A revoked beneficiary cannot be re-verified or restored.');
            $this->db->prepare("UPDATE customer_bank_accounts SET ownership_status=:status,verified_at=IF(:verified_at=1,UTC_TIMESTAMP(6),NULL),whitelist_status=IF(:verified_whitelist=1,'pending','blocked'),verification_reference=:reference,whitelisted_at=NULL,whitelisted_by=NULL,blocked_reason=IF(:verified_reason=1,NULL,:reason),updated_at=UTC_TIMESTAMP(6) WHERE id=:id")->execute(['status'=>$verified?'verified':'failed','verified_at'=>$verified?1:0,'verified_whitelist'=>$verified?1:0,'verified_reason'=>$verified?1:0,'reference'=>$verified?substr($reason,0,160):null,'reason'=>$reason,'id'=>$id]);
            $this->event($id,'admin',$adminId,$verified?'ownership_verified':'ownership_failed',$reason);$this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    public function whitelist(int $id,int $adminId,string $action,string $reason=''):void
    {
        if(!in_array($action,['whitelist','block','revoke'],true)||trim($reason)==='')throw new RuntimeException('A valid action and reason are required.');
        $this->db->beginTransaction();try{$q=$this->db->prepare('SELECT ownership_status,whitelist_status,is_active FROM customer_bank_accounts WHERE id=:id FOR UPDATE');$q->execute(['id'=>$id]);$a=$q->fetch(PDO::FETCH_ASSOC);if(!$a)throw new RuntimeException('Bank account not found.');
            if($action==='whitelist'&&($a['ownership_status']!=='verified'||!(int)$a['is_active']||$a['whitelist_status']==='revoked'))throw new RuntimeException('Only active, verified and non-revoked accounts can be whitelisted.');
            $status=['whitelist'=>'whitelisted','block'=>'blocked','revoke'=>'revoked'][$action];
            $this->db->prepare('UPDATE customer_bank_accounts SET whitelist_status=:status,whitelisted_at=IF(:action="whitelist",UTC_TIMESTAMP(6),NULL),whitelisted_by=:admin,blocked_reason=:reason,updated_at=UTC_TIMESTAMP(6) WHERE id=:id')->execute(['status'=>$status,'action'=>$action,'admin'=>$adminId,'reason'=>$reason?:null,'id'=>$id]);
            $this->event($id,'admin',$adminId,$action==='whitelist'?'whitelisted':($action==='block'?'blocked':'revoked'),$reason);$this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    private function event(int $id,string $actor,int $actorId,string $event,string $reason):void{$this->db->prepare('INSERT INTO customer_bank_account_events(bank_account_id,actor_type,actor_id,event_type,reason,created_at) VALUES(:id,:actor,:actor_id,:event,:reason,UTC_TIMESTAMP(6))')->execute(['id'=>$id,'actor'=>$actor,'actor_id'=>$actorId,'event'=>$event,'reason'=>$reason?:null]);}
    private function ulid():string{$time=(int)(microtime(true)*1000);$bytes=pack('J',$time).random_bytes(10);$alphabet='0123456789ABCDEFGHJKMNPQRSTVWXYZ';$bits='';foreach(str_split($bytes) as $b)$bits.=str_pad(decbin(ord($b)),8,'0',STR_PAD_LEFT);$out='';for($i=0;$i<26;$i++){$chunk=substr($bits,$i*5,5);$out.=$alphabet[bindec(str_pad($chunk,5,'0'))]??'0';}return substr($out,0,26);}
}
