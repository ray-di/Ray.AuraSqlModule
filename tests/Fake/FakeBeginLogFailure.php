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
     * @param mixed                $level
     * @param array<string, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (($context['function'] ?? '') === 'beginTransaction') {
            throw new RuntimeException('log store down');
        }
    }
}
