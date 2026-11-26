<?php

namespace Paymenter\Extensions\Servers\FeatherPanel;

use Exception;

class FeatherPanelApiException extends Exception
{
    public function __construct(string $message, public int $status, public string $errorCode = '', public array $data = [])
    {
        parent::__construct($message);
    }
}
