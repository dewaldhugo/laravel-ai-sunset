<?php

namespace App\Http\Controllers;

class UnrelatedController
{
    // This file never mentions the AI SDK, so the call below is not reported.
    public function run(object $shell): mixed
    {
        return $shell->prompt('Continue?', model: 'gpt-4o-unrelated');
    }
}
