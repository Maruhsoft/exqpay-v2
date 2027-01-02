<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(($argv[1]??'')===''){fwrite(STDERR,"Usage: php bin/reconcile-treasury.php /secure/path/statement.csv\nCSV columns: source_reference,amount_minor,currency_code,statement_date\n");exit(2);}
$path=$argv[1];if(!is_file($path)||!is_readable($path)){fwrite(STDERR,"Statement file is not readable.\n");exit(2);}
require dirname(__DIR__).'/vendor/autoload.php';\Exqpay\Config\Environment::load(dirname(__DIR__).'/.env');
$db=\Exqpay\Database\Connection::fromEnvironment();$service=new \Exqpay\Financial\TreasuryReconciliationService($db);
$handle=fopen($path,'rb');$header=fgetcsv($handle);$expected=['source_reference','amount_minor','currency_code','statement_date'];
if($header!==$expected){fclose($handle);fwrite(STDERR,"CSV header must be: ".implode(',',$expected)."\n");exit(2);}
$counts=['matched'=>0,'unmatched'=>0,'mismatch'=>0,'invalid'=>0];
while(($row=fgetcsv($handle))!==false){if(count($row)!==4){$counts['invalid']++;continue;}try{$result=$service->reconcileLine(trim($row[0]),(int)$row[1],strtoupper(trim($row[2])),trim($row[3]));$counts[$result['status']]++;}catch(Throwable $e){$counts['invalid']++;error_log('Treasury line rejected: '.$e->getMessage());}}
fclose($handle);fwrite(STDOUT,json_encode(['lines'=>$counts,'summary'=>$service->summary()],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
