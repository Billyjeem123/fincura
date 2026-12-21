<?php

namespace App\Exceptions;

use Exception;

class SafeHavenException extends Exception
{
    protected array $data;
    protected int $statusCode;

    public function __construct(
        string $message,
        int $statusCode = 400,
        array $data = []
    ) {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->data = $data;
    }

    public function render()
    {
        return response()->json([
            'success' => false,
            'message' => $this->getMessage(),
            'data'    => $this->data,
        ], $this->statusCode);
    }
}
