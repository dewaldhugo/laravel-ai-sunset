<?php

return [

    'default' => env('SCAN_FIXTURE_PROVIDER', 'anthropic'),

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'models' => [
                'text' => [
                    'default' => 'claude-3-5-haiku-20241022',
                    'cheapest' => 'claude-3-haiku-20240307',
                    'smartest' => 'claude-opus-5-5',
                ],
            ],
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'models' => [
                'text' => [
                    'default' => 'gpt-4o-mini',
                    'cheapest' => 'gpt-4o-mini',
                    'smartest' => env('SCAN_FIXTURE_OPENAI_SMARTEST', 'gpt-4o'),
                ],
            ],
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
        ],
    ],

];
