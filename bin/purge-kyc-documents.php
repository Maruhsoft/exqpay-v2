<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/vendor/autoload.php';
\Exqpay\Config\Environment::load(dirname(__DIR__).'/.env');
$db=\Exqpay\Database\Connection::fromEnvironment();
$days=max(30,min(3650,(int)(getenv('KYC_DOCUMENT_RETENTION_DAYS')?:365)));
$storage=new \Exqpay\Compliance\PrivateDocumentStorage();
$result=(new \Exqpay\Compliance\KycDocumentLifecycle($db,$storage))->purgeExpired($days,(int)($argv[1]??100));
fwrite(STDOUT,json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
