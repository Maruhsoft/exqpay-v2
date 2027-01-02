<?php
declare(strict_types=1);
namespace Exqpay\Compliance;
use PDO;
use RuntimeException;
final class KycDocumentLifecycle
{
    public function __construct(private PDO $db,private PrivateDocumentStorage $storage){}

    /** Legal holds block automated deletion and are recorded in the lifecycle audit trail. */
    public function setLegalHold(int $documentId,int $adminId,bool $hold,string $reason):void
    {
        $reason=trim($reason);
        if($documentId<1||$adminId<1||$reason===''||strlen($reason)>255)throw new RuntimeException('A document and a reason are required.');
        $this->db->beginTransaction();
        try{
            $q=$this->db->prepare('SELECT id,submission_id,deleted_at,legal_hold_at FROM customer_kyc_documents WHERE id=:id FOR UPDATE');$q->execute(['id'=>$documentId]);$doc=$q->fetch(PDO::FETCH_ASSOC);
            if(!$doc||(string)($doc['deleted_at']??'')!=='')throw new RuntimeException('The document is unavailable or already deleted.');
            if($hold&&$doc['legal_hold_at']===null){
                $this->db->prepare('UPDATE customer_kyc_documents SET legal_hold_at=UTC_TIMESTAMP(6),legal_hold_by=:admin,legal_hold_reason=:reason WHERE id=:id')->execute(['admin'=>$adminId,'reason'=>$reason,'id'=>$documentId]);
                $event='legal_hold';
            }elseif(!$hold&&$doc['legal_hold_at']!==null){
                $this->db->prepare('UPDATE customer_kyc_documents SET legal_hold_at=NULL,legal_hold_by=NULL,legal_hold_reason=NULL WHERE id=:id')->execute(['id'=>$documentId]);
                $event='restored';
            }else{$this->db->commit();return;}
            $this->db->prepare('INSERT INTO kyc_document_lifecycle_events(document_id,submission_id,event_type,reason,created_at) VALUES(:document,:submission,:event,:reason,UTC_TIMESTAMP(6))')->execute(['document'=>$documentId,'submission'=>$doc['submission_id'],'event'=>$event,'reason'=>$reason]);
            $this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    /** Deletes only documents whose submission is terminal and beyond the configured retention period. */
    public function purgeExpired(int $retentionDays,int $limit=100):array
    {
        if($retentionDays<30||$retentionDays>3650) throw new RuntimeException('KYC retention must be between 30 and 3650 days.');
        $limit=max(1,min(500,$limit));
        $q=$this->db->query("SELECT d.id,d.submission_id,d.storage_key FROM customer_kyc_documents d JOIN customer_kyc_submissions s ON s.id=d.submission_id WHERE d.deleted_at IS NULL AND d.legal_hold_at IS NULL AND s.status IN ('approved','rejected','superseded') AND COALESCE(s.reviewed_at,s.submitted_at)<DATE_SUB(UTC_TIMESTAMP(6),INTERVAL {$retentionDays} DAY) ORDER BY d.id LIMIT {$limit}");$items=$q->fetchAll(PDO::FETCH_ASSOC);
        $deleted=0;$failed=0;
        foreach($items as $item){
            try{
                $this->storage->delete((string)$item['storage_key']);
                $this->db->beginTransaction();
                $u=$this->db->prepare('UPDATE customer_kyc_documents SET deleted_at=UTC_TIMESTAMP(6) WHERE id=:id AND deleted_at IS NULL');$u->execute(['id'=>$item['id']]);
                if($u->rowCount()===1){
                    $this->db->prepare("INSERT INTO kyc_document_lifecycle_events(document_id,submission_id,event_type,reason,created_at) VALUES(:document,:submission,'retention_deleted','Retention period elapsed',UTC_TIMESTAMP(6))")->execute(['document'=>$item['id'],'submission'=>$item['submission_id']]);
                    $deleted++;
                }
                $this->db->commit();
            }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();$failed++;error_log('[exqpay] KYC retention item '.$item['id'].' failed: '.$e->getMessage());}
        }
        return ['examined'=>count($items),'deleted'=>$deleted,'failed'=>$failed,'retention_days'=>$retentionDays];
    }
}
