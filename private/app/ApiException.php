<?php
declare(strict_types=1);
namespace App;

final class ApiException extends \RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 400)
    {
        parent::__construct($message);
    }
}
