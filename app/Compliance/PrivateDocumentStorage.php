<?php
declare(strict_types=1);
namespace Exqpay\Compliance;
use RuntimeException;
final class PrivateDocumentStorage
{
    private string $root;
    public function __construct(?string $root=null,private ?int $maxBytes=null,private ?DocumentScanner $scanner=null)
    {
        $this->maxBytes=$this->maxBytes??max(1024,(int)(getenv('KYC_MAX_DOCUMENT_BYTES')?:10485760));
        $configured=$root??(getenv('KYC_STORAGE_PATH')?:dirname(__DIR__,2).'/var/private/kyc');$this->root=rtrim($configured,DIRECTORY_SEPARATOR);
        if($this->root===''||$this->root[0]!==DIRECTORY_SEPARATOR)throw new RuntimeException('KYC storage must use an absolute path outside the public web root.');
        if(!is_dir($this->root)&&!mkdir($this->root,0700,true)&&!is_dir($this->root))throw new RuntimeException('Private document storage is unavailable.');
        @chmod($this->root,0700);$realRoot=realpath($this->root);$publicRoot=realpath(dirname(__DIR__,2).'/public');
        if($realRoot===false||($publicRoot!==false&&($realRoot===$publicRoot||str_starts_with($realRoot,$publicRoot.DIRECTORY_SEPARATOR))))throw new RuntimeException('KYC storage must resolve outside the public web root.');
        $this->root=$realRoot;
    }
    public function store(array $file):array
    {
        if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($file['tmp_name']??'')))throw new RuntimeException('A valid uploaded document is required.');
        $tmp=(string)$file['tmp_name'];$size=filesize($tmp);
        if(!is_int($size)||$size<1||$size>$this->maxBytes)throw new RuntimeException('The document exceeds the permitted size.');
        $finfo=new \finfo(FILEINFO_MIME_TYPE);$mime=$finfo->file($tmp);$allowed=['image/jpeg','image/png','application/pdf'];
        if(!is_string($mime)||!in_array($mime,$allowed,true))throw new RuntimeException('Only JPEG, PNG and PDF documents are accepted.');
        if(str_starts_with($mime,'image/')&&@getimagesize($tmp)===false)throw new RuntimeException('The uploaded image is invalid.');
        $head=file_get_contents($tmp,false,null,0,8);if($mime==='application/pdf'&&(!is_string($head)||!str_starts_with($head,'%PDF-')))throw new RuntimeException('The uploaded PDF is invalid.');
        ($this->scanner??ClamAvTcpScanner::fromEnvironment())->scan($tmp);
        $key=bin2hex(random_bytes(32));$target=$this->root.DIRECTORY_SEPARATOR.$key.'.bin';
        if(!move_uploaded_file($tmp,$target))throw new RuntimeException('The document could not be stored.');
        @chmod($target,0600);
        return ['key'=>$key.'.bin','mime'=>$mime,'size'=>$size,'sha256'=>hash_file('sha256',$target),'filename'=>substr(basename((string)($file['name']??'document')),0,180)];
    }
    public function read(string $key):string
    {
        if(!preg_match('/^[a-f0-9]{64}\.bin$/D',$key))throw new RuntimeException('Invalid document reference.');
        $path=$this->root.DIRECTORY_SEPARATOR.$key;$real=realpath($path);
        if($real===false||!str_starts_with($real,$this->root.DIRECTORY_SEPARATOR))throw new RuntimeException('Document not found.');
        $data=file_get_contents($real);if(!is_string($data))throw new RuntimeException('Document could not be read.');return $data;
    }
    public function delete(string $key):void
    {
        if(!preg_match('/^[a-f0-9]{64}\.bin$/D',$key))return;$path=$this->root.DIRECTORY_SEPARATOR.$key;
        if(is_file($path)&&!@unlink($path))throw new RuntimeException('The private document could not be deleted.');
    }
}
