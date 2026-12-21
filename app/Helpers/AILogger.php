<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Log;

class AILogger
{

    public  static function log(string $message, array $context = []): void
    {
        Log::channel('ai')->info($message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        Log::channel('ai')->error($message, $context);
    }

    public static  function debug(string $message, array $context = []): void
    {
        Log::channel('ai')->debug($message, $context);
    }
}
