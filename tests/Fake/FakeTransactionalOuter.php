<?php

declare(strict_types=1);

namespace Ray\AuraSqlModule;

use Ray\AuraSqlModule\Annotation\Transactional;
use Throwable;

class FakeTransactionalOuter
{
    public function __construct(private readonly FakeTransactionalService $inner)
    {
    }

    #[Transactional]
    public function writeAndCallInner(): void
    {
        $this->inner->pdo->perform('INSERT INTO item (name) VALUES (?)', ['outer']);
        $this->inner->write('inner');
    }

    #[Transactional]
    public function writeAndCatchInner(): void
    {
        $this->inner->pdo->perform('INSERT INTO item (name) VALUES (?)', ['outer']);
        try {
            $this->inner->write('inner');
        } catch (Throwable) {
        }
    }
}
