<?php

declare(strict_types=1);

namespace Ray\AuraSqlModule;

use Aura\Sql\ExtendedPdoInterface;
use Ray\AuraSqlModule\Annotation\Transactional;
use Throwable;

class FakeTransactionalService
{
    public function __construct(public readonly ExtendedPdoInterface $pdo)
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS item (name)');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('CREATE TABLE IF NOT EXISTS parent (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS child (parent_id REFERENCES parent (id) DEFERRABLE INITIALLY DEFERRED)');
    }

    /** The deferred foreign key fails only at commit, and SQLite keeps the transaction open */
    #[Transactional]
    public function writeOrphan(): void
    {
        $this->pdo->perform('INSERT INTO item (name) VALUES (?)', ['written']);
        $this->pdo->exec('INSERT INTO child (parent_id) VALUES (1)');
    }

    #[Transactional]
    public function write(string $name): void
    {
        $this->pdo->perform('INSERT INTO item (name) VALUES (?)', [$name]);
    }

    #[Transactional]
    public function writeThenThrow(Throwable $e): void
    {
        $this->pdo->perform('INSERT INTO item (name) VALUES (?)', ['written']);

        throw $e;
    }

    #[Transactional]
    public function commitThenThrow(Throwable $e): void
    {
        $this->pdo->perform('INSERT INTO item (name) VALUES (?)', ['written']);
        $this->pdo->commit();

        throw $e;
    }

    #[Transactional]
    public function writeThenTypeError(): void
    {
        $this->pdo->perform('INSERT INTO item (name) VALUES (?)', ['written']);
        (static fn (int $id): int => $id)('not an int'); // @phpstan-ignore-line
    }

    /** @return list<string> */
    public function names(): array
    {
        /** @var list<string> $names */
        $names = $this->pdo->fetchCol('SELECT name FROM item ORDER BY name');

        return $names;
    }
}
