<?php
declare(strict_types=1);
namespace Exqpay\Financial;
use PDO;
use RuntimeException;
final class TreasuryReconciliationService
{
    public function __construct(private PDO $db){}
    public function reconcileLine(string $source,int $amount,string $currency,string $date):array
    {
        if(!preg_match('/^[A-Za-z0-9._:-]{8,160}$/D',$source)||$amount<1||!preg_match('/^[A-Z]{3}$/D',$currency)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))throw new RuntimeException('Invalid treasury statement line.');
        $this->db->beginTransaction();
        try{
            $q=$this->db->prepare('SELECT id,amount_minor,currency_code FROM financial_funding_events WHERE source_reference=:source FOR UPDATE');$q->execute(['source'=>$source]);$funding=$q->fetch(PDO::FETCH_ASSOC);
            $status='unmatched';$reason=null;$fundingId=null;$withdrawalId=null;
            if($funding){$fundingId=(int)$funding['id'];if((int)$funding['amount_minor']===$amount&&$funding['currency_code']===$currency)$status='matched';else{$status='mismatch';$reason='Statement amount or currency differs from the confirmed funding event.';}}
            else{
                $payout=$this->db->prepare("SELECT id,amount_minor,currency_code FROM withdrawal_requests WHERE payout_reference=:source AND status='paid' FOR UPDATE");$payout->execute(['source'=>$source]);$withdrawal=$payout->fetch(PDO::FETCH_ASSOC);
                if($withdrawal){$withdrawalId=(int)$withdrawal['id'];if((int)$withdrawal['amount_minor']===$amount&&$withdrawal['currency_code']===$currency)$status='matched';else{$status='mismatch';$reason='Statement amount or currency differs from the completed payout.';}}
            }
            $this->db->prepare('INSERT INTO treasury_statement_lines(source_reference,amount_minor,currency_code,statement_date,reconciliation_status,funding_event_id,withdrawal_id,mismatch_reason,created_at,reconciled_at) VALUES(:source,:amount,:currency,:date,:status,:funding,:withdrawal,:reason,UTC_TIMESTAMP(6),IF(:status2=\'unmatched\',NULL,UTC_TIMESTAMP(6))) ON DUPLICATE KEY UPDATE amount_minor=VALUES(amount_minor),currency_code=VALUES(currency_code),statement_date=VALUES(statement_date),reconciliation_status=VALUES(reconciliation_status),funding_event_id=VALUES(funding_event_id),withdrawal_id=VALUES(withdrawal_id),mismatch_reason=VALUES(mismatch_reason),reconciled_at=VALUES(reconciled_at)')->execute(['source'=>$source,'amount'=>$amount,'currency'=>$currency,'date'=>$date,'status'=>$status,'funding'=>$fundingId,'withdrawal'=>$withdrawalId,'reason'=>$reason,'status2'=>$status]);
            $this->db->commit();return ['source_reference'=>$source,'status'=>$status,'funding_event_id'=>$fundingId,'withdrawal_id'=>$withdrawalId,'reason'=>$reason];
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function summary():array
    {
        return $this->db->query("SELECT reconciliation_status,currency_code,COUNT(*) line_count,COALESCE(SUM(amount_minor),0) amount_minor FROM treasury_statement_lines GROUP BY reconciliation_status,currency_code ORDER BY reconciliation_status,currency_code")->fetchAll(PDO::FETCH_ASSOC);
    }
}
