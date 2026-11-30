<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * An agent that brings its own conversation history.
 */
class ConversationalAgent implements Agent, Conversational
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Continue the conversation.';
    }

    public function messages(): iterable
    {
        return [
            new Message('user', 'Earlier question from bob@example.com'),
            new Message('assistant', 'Earlier answer'),
        ];
    }
}
