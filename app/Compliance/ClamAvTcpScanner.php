<?php
declare(strict_types=1);
namespace Exqpay\Compliance;
use RuntimeException;
final class ClamAvTcpScanner implements DocumentScanner
{
    public function __construct(private string $host,private int $port=3310,private float $timeout=8.0){}
    public static function fromEnvironment():self{return new self(trim((string)(getenv('KYC_AV_HOST')?:'')),max(1,(int)(getenv('KYC_AV_PORT')?:3310)));}
    public function scan(string $path):void
    {
        if($this->host===''||!is_file($path)||!is_readable($path))throw new RuntimeException('Document malware scanning is not configured or the file cannot be scanned.');
        $socket=@stream_socket_client('tcp://'.$this->host.':'.$this->port,$errno,$error,$this->timeout,STREAM_CLIENT_CONNECT);
        if(!is_resource($socket))throw new RuntimeException('Document malware scanning is unavailable. Please retry later.');
        stream_set_timeout($socket,(int)$this->timeout);
        try{
            if(fwrite($socket,"zINSTREAM\0")!==10)throw new RuntimeException('The malware scanner connection failed.');
            $handle=fopen($path,'rb');if(!$handle)throw new RuntimeException('The uploaded document cannot be scanned.');
            try{while(!feof($handle)){$chunk=fread($handle,8192);if($chunk===false)throw new RuntimeException('The uploaded document could not be read for scanning.');if($chunk==='')continue;$length=strlen($chunk);if(fwrite($socket,pack('N',$length).$chunk)!==$length+4)throw new RuntimeException('The malware scanner connection was interrupted.');}}finally{fclose($handle);}
            fwrite($socket,pack('N',0));$response=stream_get_contents($socket);$meta=stream_get_meta_data($socket);
            if(($meta['timed_out']??false)||!is_string($response)||$response==='')throw new RuntimeException('The malware scanner did not return a result.');
            if(preg_match('/FOUND\s*$/i',$response))throw new RuntimeException('The uploaded document was rejected by malware scanning.');
            if(!preg_match('/\bOK\s*$/i',$response))throw new RuntimeException('The malware scanner returned an inconclusive result.');
        }finally{fclose($socket);}
    }
}
