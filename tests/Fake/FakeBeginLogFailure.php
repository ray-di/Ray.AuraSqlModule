<?php

declare(strict_types=1);

namespace Ray\AuraSqlModule;

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/** Fails when the profiler logs a beginTransaction(), which happens after the native begin */
final class FakeBeginLogFailure extends AbstractLogger
{
    /**
     * Untyped $message keeps the signature compatible with psr/log 1.x, which composer.json still allows
     *
     * @param mixed                $level
     * @param string|Stringable    $message
     * @param array<string, mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        if (($context['function'] ?? '') === 'beginTransaction') {
            throw new RuntimeException('log store down');
        }
    }
}
