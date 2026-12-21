<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Log;

class MigrationLogger
{
    public  static function log(string $message, array $context = []): void
    {
        Log::channel('migration')->info($message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        Log::channel('migration')->error($message, $context);
    }


    public static function warning(string $message, array $context = []): void
    {
        Log::channel('migration')->warning($message, $context);
    }


    public static  function debug(string $message, array $context = []): void
    {
        Log::channel('migration')->debug($message, $context);
    }
}
