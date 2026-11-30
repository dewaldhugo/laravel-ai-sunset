<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction\Redactors;

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\RedactionContext;

/**
 * Replaces API keys, tokens and passwords.
 *
 * It knows the shapes of keys from OpenAI and Anthropic (`sk-`), AWS, GitHub, Slack, Google
 * and Stripe, JSON web tokens, private key blocks, and `Bearer` tokens. It also replaces the
 * value in an assignment such as `api_key=abc12345` or `"password": "hunter2222"`.
 *
 * Placeholder: `[SECRET_1]`.
 */
final class ApiKeyRedactor implements Redactor
{
    /**
     * Shapes that are secrets in full.
     *
     * @var list<string>
     */
    private const SHAPES = [
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s',
        '/\beyJ[A-Za-z0-9_\-]{8,}\.eyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}/',
        '/\bsk-(?:ant-|proj-)?[A-Za-z0-9_\-]{20,}/',
        '/\b(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9]{16,}/',
        '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
        '/\bgh[pousr]_[A-Za-z0-9]{36,}/',
        '/\bgithub_pat_[A-Za-z0-9_]{50,}/',
        '/\bxox[abprs]-[A-Za-z0-9\-]{10,}/',
        '/\bAIza[0-9A-Za-z_\-]{35}/',
    ];

    public function name(): string
    {
        return 'api-key';
    }

    public function redact(string $text, RedactionContext $context): string
    {
        foreach (self::SHAPES as $pattern) {
            $text = (string) preg_replace_callback(
                $pattern,
                static fn (array $match): string => $context->placeholder('SECRET', $match[0]),
                $text,
            );
        }

        // "Bearer <token>": keep the word, replace the token.
        $text = (string) preg_replace_callback(
            '/\b(Bearer\s+)(?!\[[A-Z_]+_\d+\])([A-Za-z0-9._~+\/\-]{16,}=*)/i',
            static fn (array $match): string => $match[1].$context->placeholder('SECRET', $match[2]),
            $text,
        );

        // "key = value": keep the key and the quotes, replace the value.
        return (string) preg_replace_callback(
            '/\b(api[_-]?key|apikey|secret|access[_-]?token|auth[_-]?token|token|password|passwd|pwd)\b(["\']?\s*[:=]\s*)(["\']?)(?!\[[A-Z_]+_\d+\])([^\s"\',;&]{8,})(\3)/i',
            static fn (array $match): string => $match[1].$match[2].$match[3].$context->placeholder('SECRET', $match[4]).$match[5],
            $text,
        );
    }
}
