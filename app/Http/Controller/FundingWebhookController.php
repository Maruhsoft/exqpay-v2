<?php
declare(strict_types=1);
namespace Exqpay\Http\Controller;
use Exqpay\Financial\FundingService;
use Exqpay\Http\Request;
use Exqpay\Http\Response;
use RuntimeException;
final class FundingWebhookController
{
    public function __construct(private FundingService $funding){}
    public function confirmed(Request $r):Response
    {
        $secret=(string)(getenv('FUNDING_WEBHOOK_SECRET')?:'');$signature=(string)($r->header('x-exqpay-signature')??'');
        if(strlen($secret)<32||!preg_match('/^[a-f0-9]{64}$/D',$signature)||!hash_equals(hash_hmac('sha256',$r->rawBody,$secret),$signature))return Response::failure('UNAUTHORIZED','Funding confirmation signature is invalid.',401,[],$r->requestId);
        $body=$r->json();if(!is_array($body))return Response::failure('INVALID_REQUEST','A valid funding confirmation is required.',400,[],$r->requestId);
        try{
            $result=$this->funding->creditConfirmed((int)($body['customer_id']??0),(int)($body['amount_minor']??0),strtoupper((string)($body['currency_code']??'')),(string)($body['source_reference']??''),(string)($r->header('idempotency-key')??''));
            return Response::success($result,200,$r->requestId);
        }catch(RuntimeException $e){return Response::failure('FUNDING_NOT_POSTED',$e->getMessage(),422,[],$r->requestId);}
    }
}
