<?php

declare(strict_types=1);

namespace Ray\AuraSqlModule;

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/** Fails when the profiler logs the given PDO call, which happens after the native call */
final class FakeLogFailure extends AbstractLogger
{
    public function __construct(private string $function)
    {
    }

    /**
     * Untyped $message keeps the signature compatible with psr/log 1.x, which composer.json still allows
     *
     * @param mixed                $level
     * @param string|Stringable    $message
     * @param array<string, mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        if (($context['function'] ?? '') === $this->function) {
            throw new RuntimeException('log store down');
        }
    }
}
