<?php
namespace Croc;

class ApiError extends \Exception
{
    public function __construct(string $message, public int $status = 400)
    {
        parent::__construct($message);
    }
}
