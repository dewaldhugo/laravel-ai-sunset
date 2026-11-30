<?php

namespace App\Support;

// Looks like an agent call, but this class is not an agent. Calls on it must never be reported.
class NotAnAgent
{
    public function prompt(string $text, array $attachments = [], ?string $provider = null, ?string $model = null): string
    {
        return $text;
    }
}
