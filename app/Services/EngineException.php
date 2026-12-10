<?php
namespace App\Services;
use RuntimeException;
class EngineException extends RuntimeException { public function __construct(public string $errorCode, public int $httpStatus=400){parent::__construct($errorCode);} }
