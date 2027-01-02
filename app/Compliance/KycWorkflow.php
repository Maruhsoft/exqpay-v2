<?php
declare(strict_types=1);
namespace Exqpay\Compliance;

use PDO;
use RuntimeException;
use Exqpay\Security\Mfa\SecretCipher;

final class KycWorkflow
{
    public function __construct(private PDO $db, private PrivateDocumentStorage $storage, private SecretCipher $cipher) {}

    public function status(int $customerId): array
    {
        $q=$this->db->prepare("SELECT c.kyc_status,c.kyc_level,c.kyc_reviewed_at,s.id submission_id,s.submission_number,s.status submission_status,s.requested_information,s.decision_reason,s.submitted_at FROM customers c LEFT JOIN customer_kyc_submissions s ON s.id=(SELECT MAX(s2.id) FROM customer_kyc_submissions s2 WHERE s2.customer_id=c.id AND s2.status<>'superseded') WHERE c.id=:id");
        $q->execute(['id'=>$customerId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row) throw new RuntimeException('Customer not found.');
        return $row;
    }


    public function customerHistory(int $customerId): array
    {
        $q=$this->db->prepare("SELECT id,submission_number,status,legal_name,document_type,submitted_at,reviewed_at,requested_information,decision_reason FROM customer_kyc_submissions WHERE customer_id=:id ORDER BY submission_number DESC LIMIT 25");
        $q->execute(['id'=>$customerId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function submit(int $customerId,array $data,array $files): int
    {
        $legal=$this->required($data,'legal_name',160);
        $dob=$this->required($data,'date_of_birth',10);
        $country=strtoupper($this->required($data,'country_code',2));
        $address=$this->required($data,'residential_address',500);
        $type=(string)($data['document_type']??'');
        $number=$this->required($data,'document_number',100);
        if(!preg_match('/^[A-Z]{2}$/D',$country)||!in_array($type,['national_id','passport','drivers_license','residence_permit'],true)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$dob)||$dob>=gmdate('Y-m-d')) throw new RuntimeException('Check the identity details and try again.');
        $uploads=[];
        try {
            foreach(['identity_front','identity_back','selfie','address_proof'] as $kind) {
                if(isset($files[$kind]) && is_array($files[$kind]) && ($files[$kind]['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) $uploads[$kind]=$this->storage->store($files[$kind]);
            }
            if(!isset($uploads['identity_front'])) throw new RuntimeException('Upload the front of your identity document.');
            $this->db->beginTransaction();
            $lock=$this->db->prepare('SELECT kyc_status FROM customers WHERE id=:id FOR UPDATE');$lock->execute(['id'=>$customerId]);$current=$lock->fetchColumn();
            if($current===false) throw new RuntimeException('Customer not found.');
            if(!in_array($current,['not_started','action_required','rejected'],true)) throw new RuntimeException('A submission is already under review or verification is already complete.');
            $n=$this->db->prepare('SELECT COALESCE(MAX(submission_number),0)+1 FROM customer_kyc_submissions WHERE customer_id=:id');$n->execute(['id'=>$customerId]);$numbering=(int)$n->fetchColumn();
            $this->db->prepare("UPDATE customer_kyc_submissions SET status='superseded',updated_at=UTC_TIMESTAMP(6) WHERE customer_id=:id AND status IN ('pending','action_required')")->execute(['id'=>$customerId]);
            $insert=$this->db->prepare("INSERT INTO customer_kyc_submissions(customer_id,submission_number,status,legal_name,date_of_birth,country_code,residential_address,document_type,document_number_ciphertext,document_number_fingerprint,submitted_at,created_at,updated_at) VALUES(:customer,:num,'pending',:name,:dob,:country,:address,:type,:cipher,:fingerprint,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
            $insert->execute(['customer'=>$customerId,'num'=>$numbering,'name'=>$legal,'dob'=>$dob,'country'=>$country,'address'=>$address,'type'=>$type,'cipher'=>$this->cipher->encrypt($number),'fingerprint'=>$this->fingerprint($number)]);
            $submission=(int)$this->db->lastInsertId();
            foreach($uploads as $kind=>$f) {
                $this->db->prepare('INSERT INTO customer_kyc_documents(submission_id,document_kind,storage_key,original_filename,detected_mime,byte_size,sha256,uploaded_at) VALUES(:sid,:kind,:key,:name,:mime,:size,:hash,UTC_TIMESTAMP(6))')->execute(['sid'=>$submission,'kind'=>$kind,'key'=>$f['key'],'name'=>$f['filename'],'mime'=>$f['mime'],'size'=>$f['size'],'hash'=>hex2bin($f['sha256'])]);
            }
            $this->db->prepare("UPDATE customers SET kyc_status='pending',kyc_level='none',kyc_reviewed_at=NULL,kyc_reviewed_by=NULL,updated_at=UTC_TIMESTAMP(6) WHERE id=:id")->execute(['id'=>$customerId]);
            $this->db->prepare("INSERT INTO customer_kyc_review_events(submission_id,actor_type,actor_id,event_type,reason,created_at) VALUES(:sid,'customer',:actor,:event,NULL,UTC_TIMESTAMP(6))")->execute(['sid'=>$submission,'actor'=>$customerId,'event'=>$numbering>1?'resubmitted':'submitted']);
            $this->db->commit();return $submission;
        } catch(\Throwable $e) {
            if($this->db->inTransaction())$this->db->rollBack();
            foreach($uploads as $f)$this->storage->delete($f['key']);
            throw $e;
        }
    }

    public function queue(string $status='pending'): array
    {
        if(!in_array($status,['pending','action_required','approved','rejected','all'],true))throw new RuntimeException('Invalid KYC queue filter.');
        $where=$status==='all'?'':'WHERE s.status=:status';
        $q=$this->db->prepare("SELECT s.id,s.customer_id,s.submission_number,s.status,s.legal_name,s.date_of_birth,s.country_code,s.residential_address,s.document_type,s.submitted_at,c.email,c.display_name FROM customer_kyc_submissions s JOIN customers c ON c.id=s.customer_id {$where} ORDER BY s.submitted_at ASC LIMIT 200");
        $q->execute($status==='all'?[]:['status'=>$status]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function review(int $submissionId,int $adminId,string $decision,string $reason='',string $level='standard'): void
    {
        if(!in_array($decision,['request_info','approve','reject'],true)||strlen($reason)>1000||($decision!=='approve'&&trim($reason)===''))throw new RuntimeException('A valid review decision and reason are required.');
        if($decision==='approve'&&!in_array($level,['basic','standard','enhanced'],true))throw new RuntimeException('Invalid KYC level.');
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT customer_id,status FROM customer_kyc_submissions WHERE id=:id FOR UPDATE');$q->execute(['id'=>$submissionId]);$s=$q->fetch(PDO::FETCH_ASSOC);
            if(!$s||!in_array($s['status'],['pending','action_required'],true))throw new RuntimeException('This submission is no longer reviewable.');
            $status=['request_info'=>'action_required','approve'=>'approved','reject'=>'rejected'][$decision];
            $this->db->prepare('UPDATE customer_kyc_submissions SET status=:status,reviewed_at=UTC_TIMESTAMP(6),reviewed_by=:admin,decision_reason=:reason,requested_information=:requested,updated_at=UTC_TIMESTAMP(6) WHERE id=:id')->execute(['status'=>$status,'admin'=>$adminId,'reason'=>$decision==='approve'?null:$reason,'requested'=>$decision==='request_info'?$reason:null,'id'=>$submissionId]);
            $this->db->prepare('UPDATE customers SET kyc_status=:status,kyc_level=:level,kyc_reviewed_at=UTC_TIMESTAMP(6),kyc_reviewed_by=:admin,updated_at=UTC_TIMESTAMP(6) WHERE id=:customer')->execute(['status'=>$status==='action_required'?'action_required':$status,'level'=>$decision==='approve'?$level:'none','admin'=>$adminId,'customer'=>$s['customer_id']]);
            $event=['request_info'=>'requested_information','approve'=>'approved','reject'=>'rejected'][$decision];
            $this->db->prepare("INSERT INTO customer_kyc_review_events(submission_id,actor_type,actor_id,admin_id,event_type,reason,created_at) VALUES(:sid,'admin',:actor_id,:admin_id,:event,:reason,UTC_TIMESTAMP(6))")->execute(['sid'=>$submissionId,'actor_id'=>$adminId,'admin_id'=>$adminId,'event'=>$event,'reason'=>$reason?:null]);
            $this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    public function documentMetadata(int $submissionId): array
    {
        $q=$this->db->prepare('SELECT id,document_kind,original_filename,detected_mime,byte_size,uploaded_at,legal_hold_at,legal_hold_reason FROM customer_kyc_documents WHERE submission_id=:id AND deleted_at IS NULL ORDER BY id');
        $q->execute(['id'=>$submissionId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function documents(int $submissionId): array
    {
        $q=$this->db->prepare('SELECT id,document_kind,storage_key,original_filename,detected_mime,byte_size FROM customer_kyc_documents WHERE submission_id=:id AND deleted_at IS NULL ORDER BY id');$q->execute(['id'=>$submissionId]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function fingerprint(string $value):string{$key=(string)getenv('KYC_DOCUMENT_FINGERPRINT_KEY');if(strlen($key)<32)throw new RuntimeException('KYC_DOCUMENT_FINGERPRINT_KEY must contain at least 32 random characters.');return hash_hmac('sha256',strtolower($value),$key,true);}
    private function validDate(string $value):bool{$date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $date!==false&&$date->format('Y-m-d')===$value;}
    private function required(array $data,string $key,int $max):string{$v=trim((string)($data[$key]??''));if($v===''||strlen($v)>$max)throw new RuntimeException('Required identity information is missing or invalid.');return $v;}
}
