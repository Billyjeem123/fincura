<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Log;

class ReconcileLogger
{

    public  static function log(string $message, array $context = []): void
    {
        Log::channel('reconcile')->info($message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        Log::channel('reconcile')->error($message, $context);
    }

    public static  function debug(string $message, array $context = []): void
    {
        Log::channel('reconcile')->debug($message, $context);
    }

    public  static function warning(string $message, array $context = []): void
    {
        Log::channel('reconcile')->warning($message, $context);
    }
    public  static function critical(string $message, array $context = []): void
    {
        Log::channel('reconcile')->critical($message, $context);
    }
}
