<?php
declare(strict_types=1);
namespace Exqpay\Compliance;
interface DocumentScanner { public function scan(string $path): void; }
