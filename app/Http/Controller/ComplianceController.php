<?php
declare(strict_types=1);
namespace Exqpay\Http\Controller;

use Exqpay\Compliance\KycWorkflow;
use Exqpay\Compliance\KycDocumentLifecycle;
use Exqpay\Compliance\PrivateDocumentStorage;
use Exqpay\Financial\BankBeneficiaryWorkflow;
use Exqpay\Financial\WithdrawalService;
use Exqpay\Http\Request;
use Exqpay\Http\Response;
use Exqpay\Security\CsrfToken;
use Exqpay\Security\Permission;
use Exqpay\Security\Principal;
use Exqpay\Security\SessionCookiePolicy;
use Exqpay\Security\SessionStore;
use Exqpay\Security\SecurityEventLogger;
use Exqpay\Security\StepUpGuard;
use RuntimeException;

final class ComplianceController
{
    public function __construct(
        private SessionStore $sessions,
        private StepUpGuard $stepUp,
        private Permission $permissions,
        private KycWorkflow $kyc,
        private PrivateDocumentStorage $documents,
        private BankBeneficiaryWorkflow $banks,
        private WithdrawalService $withdrawals,
        private ?SecurityEventLogger $securityEvents = null,
        private ?\Exqpay\Financial\TreasuryReconciliationService $treasury = null,
        private ?\Exqpay\Financial\FundingService $funding = null,
        private ?KycDocumentLifecycle $documentLifecycle = null
    ) {}

    public function adminTreasurySummary(Request $r):Response{$p=$this->admin($r,'treasury.reconcile');if(!$p)return $this->denied($r);if(!$this->treasury)return $this->error($r,'TREASURY_UNAVAILABLE','Treasury reconciliation is unavailable.',503);return Response::success(['items'=>$this->treasury->summary()],200,$r->requestId);}
    public function customerFinancialAccounts(Request $r):Response{$p=$this->customer($r);if(!$p)return $this->unauth($r);return Response::success(['items'=>$this->funding?->customerAccounts($p->id)??[]],200,$r->requestId);}
    public function customerKycStatus(Request $r):Response{$p=$this->customer($r);if(!$p)return $this->unauth($r);try{return Response::success($this->kyc->status($p->id),200,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'NOT_FOUND',$this->safeMessage($e),404);}}
    public function customerKycHistory(Request $r):Response{$p=$this->customer($r);if(!$p)return $this->unauth($r);return Response::success(['items'=>$this->kyc->customerHistory($p->id)],200,$r->requestId);}
    public function customerKycSubmit(Request $r):Response
    {
        $p=$this->customer($r);if(!$p)return $this->unauth($r);if(!$this->csrf($r,'customer'))return $this->csrfError($r);
        $data=$_POST;try{$id=$this->kyc->submit($p->id,$data,is_array($_FILES??null)?$_FILES:[]);return Response::success(['submission_id'=>$id,'status'=>'pending'],201,$r->requestId);}
        catch(RuntimeException $e){return $this->error($r,'KYC_SUBMISSION_FAILED',$this->safeMessage($e),422);}
    }
    public function adminKycLegalHold(Request $r):Response{$p=$this->admin($r,'kyc.retention.manage',true);if(!$p)return $this->denied($r);$b=$r->json()??[];if(!$this->documentLifecycle)return $this->error($r,'KYC_LIFECYCLE_UNAVAILABLE','Document lifecycle controls are unavailable.',503);try{$this->documentLifecycle->setLegalHold((int)($b['document_id']??0),$p->id,($b['hold']??false)===true,(string)($b['reason']??''));return Response::success(['status'=>'legal_hold_updated'],200,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'KYC_LEGAL_HOLD_FAILED',$this->safeMessage($e),422);}}
    public function adminKycQueue(Request $r):Response
    {
        $p=$this->admin($r,'kyc.read');if(!$p)return $this->denied($r);try{return Response::success(['items'=>$this->kyc->queue((string)($r->query['status']??'pending'))],200,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'INVALID_FILTER',$this->safeMessage($e),422);}
    }
    public function adminKycReview(Request $r):Response
    {
        $p=$this->admin($r,'kyc.review',true);if(!$p)return $this->denied($r);$b=$r->json()??[];try{$this->kyc->review((int)($b['submission_id']??0),$p->id,(string)($b['decision']??''),(string)($b['reason']??''),(string)($b['level']??'standard'));return Response::success(['status'=>'review_saved'],200,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'KYC_REVIEW_FAILED',$this->safeMessage($e),422);}
    }
    public function adminKycDocuments(Request $r):Response
    {
        $p=$this->admin($r,'kyc.read');if(!$p)return $this->denied($r);
        return Response::success(['items'=>$this->kyc->documentMetadata((int)($r->query['submission_id']??0))],200,$r->requestId);
    }
    public function adminKycDocument(Request $r):Response
    {
        $p=$this->admin($r,'kyc.read',true);if(!$p)return $this->denied($r);$id=(int)($r->query['id']??0);
        try{$q=$this->kyc->documents((int)($r->query['submission_id']??0));$doc=null;foreach($q as $item)if((int)$item['id']===$id)$doc=$item;if(!$doc)return $this->error($r,'NOT_FOUND','Document not found.',404);$this->securityEvents?->record('kyc.document.viewed',$p,['submission_id'=>(int)($r->query['submission_id']??0),'document_id'=>$id],$r->requestId);$bytes=$this->documents->read((string)$doc['storage_key']);return new Response(200,['Content-Type'=>$doc['detected_mime'],'Content-Length'=>(string)strlen($bytes),'Content-Disposition'=>'inline; filename="kyc-document"','Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff','Content-Security-Policy'=>"default-src 'none'; sandbox"],$bytes);}catch(RuntimeException){return $this->error($r,'DOCUMENT_UNAVAILABLE','The document could not be retrieved.',404);}
    }
    public function customerBankAccounts(Request $r):Response{$p=$this->customer($r);if(!$p)return $this->unauth($r);return Response::success(['items'=>$this->banks->customerAccounts($p->id)],200,$r->requestId);}
    public function customerBankAdd(Request $r):Response{$p=$this->customer($r);if(!$p)return $this->unauth($r);if(!$this->csrf($r,'customer'))return $this->csrfError($r);$b=$r->json()??[];try{$id=$this->banks->add($p->id,$b);$account=null;foreach($this->banks->customerAccounts($p->id) as $item)if((int)$item['id']===$id)$account=$item;return Response::success(['bank_account_id'=>$id,'ownership_status'=>$account['ownership_status']??'pending','whitelist_status'=>$account['whitelist_status']??'pending','verification_method'=>$account['verification_method']??'manual_review'],201,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'BANK_ACCOUNT_ADD_FAILED',$this->safeMessage($e),422);}}
    public function adminBankQueue(Request $r):Response{$p=$this->admin($r,'bank_accounts.read');if(!$p)return $this->denied($r);return Response::success(['items'=>$this->banks->queue((string)($r->query['status']??'pending'))],200,$r->requestId);}
    public function adminBankVerify(Request $r):Response{$p=$this->admin($r,'bank_accounts.verify',true);if(!$p)return $this->denied($r);$b=$r->json()??[];try{$this->banks->verifyOwnership((int)($b['bank_account_id']??0),$p->id,($b['verified']??false)===true,(string)($b['reason']??''));return Response::success(['status'=>'verification_updated'],200,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'BANK_VERIFICATION_FAILED',$this->safeMessage($e),422);}}
    public function adminBankWhitelist(Request $r):Response{$p=$this->admin($r,'bank_accounts.whitelist',true);if(!$p)return $this->denied($r);$b=$r->json()??[];try{$this->banks->whitelist((int)($b['bank_account_id']??0),$p->id,(string)($b['action']??''),(string)($b['reason']??''));return Response::success(['status'=>'beneficiary_updated'],200,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'BANK_WHITELIST_FAILED',$this->safeMessage($e),422);}}
    public function customerWithdrawalRequest(Request $r):Response{$p=$this->customer($r);if(!$p)return $this->unauth($r);if(!$this->csrf($r,'customer'))return $this->csrfError($r);$b=$r->json()??[];try{$result=$this->withdrawals->request($p->id,(int)($b['bank_account_id']??0),(int)($b['amount_minor']??0),strtoupper((string)($b['currency_code']??'')),(string)($r->header('idempotency-key')??''),(string)($b['note']??''));return Response::success($result,201,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'WITHDRAWAL_REJECTED',$this->safeMessage($e),422);}}
    public function customerWithdrawalHistory(Request $r):Response{$p=$this->customer($r);if(!$p)return $this->unauth($r);return Response::success(['items'=>$this->withdrawals->customerHistory($p->id)],200,$r->requestId);}
    public function adminWithdrawalQueue(Request $r):Response{$p=$this->admin($r,'withdrawals.read');if(!$p)return $this->denied($r);return Response::success(['items'=>$this->withdrawals->queue((string)($r->query['status']??'pending_review'))],200,$r->requestId);}
    public function adminWithdrawalReview(Request $r):Response{$p=$this->admin($r,'withdrawals.review',true);if(!$p)return $this->denied($r);$b=$r->json()??[];try{$this->withdrawals->review((int)($b['withdrawal_id']??0),$p->id,(string)($b['decision']??''),(string)($b['reason']??''));return Response::success(['status'=>'withdrawal_reviewed'],200,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'WITHDRAWAL_REVIEW_FAILED',$this->safeMessage($e),422);}}
    public function adminWithdrawalPaid(Request $r):Response{$p=$this->admin($r,'withdrawals.review',true);if(!$p)return $this->denied($r);$b=$r->json()??[];try{$this->withdrawals->markPaid((int)($b['withdrawal_id']??0),$p->id,(string)($b['bank_reference']??''));return Response::success(['status'=>'paid'],200,$r->requestId);}catch(RuntimeException $e){return $this->error($r,'WITHDRAWAL_SETTLEMENT_FAILED',$this->safeMessage($e),422);}}

    private function customer(Request $r):?Principal{return $this->principal($r,'customer');}
    private function admin(Request $r,string $permission,bool $fresh=false):?Principal{$p=$this->principal($r,'admin');if(!$p||!$this->permissions->allows($p,$permission))return null;if($fresh){$token=$this->cookie($r,SessionCookiePolicy::admin($this->secure())['name']);if(!$token||!$this->stepUp->hasRecentMfa('admin',$token))return null;}return $p;}
    private function principal(Request $r,string $type):?Principal{$token=$this->cookie($r,SessionCookiePolicy::$type($this->secure())['name']);return $token?$this->sessions->resolve($type,$token):null;}
    private function csrf(Request $r,string $type):bool{return CsrfToken::matches($this->cookie($r,($this->secure()?'__Host-':'').'exqpay_csrf_'.$type),$r->header('x-csrf-token'));}
    private function cookie(Request $r,string $name):?string{foreach(explode(';',$r->header('cookie')??'') as $part){$v=explode('=',trim($part),2);if(count($v)===2&&hash_equals($name,trim($v[0])))return rawurldecode($v[1]);}return null;}
    private function secure():bool{return getenv('SESSION_SECURE_COOKIE')==='true'||getenv('APP_ENV')==='production';}
    private function unauth(Request $r):Response{return $this->error($r,'UNAUTHENTICATED','Authentication is required.',401);}
    private function denied(Request $r):Response{return $this->error($r,'FORBIDDEN','You are not authorised to perform this action. Ensure your administrator MFA was recently verified.',403);}
    private function csrfError(Request $r):Response{return $this->error($r,'CSRF_FAILED','The request could not be verified.',403);}
    private function safeMessage(RuntimeException $e):string{return $e instanceof \PDOException?'The request could not be completed.':$e->getMessage();}
    private function error(Request $r,string $code,string $message,int $status):Response{return Response::failure($code,$message,$status,[],$r->requestId);}
}
