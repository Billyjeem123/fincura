<?php

return [
    'provider' => env('AI_PROVIDER', 'openai'),
    'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
    'openai_api_key' => env('OPENAI_API_KEY'),
    'openai_base' => env('OPENAI_BASE', 'https://api.openai.com'),
];
