<?php

declare(strict_types=1);

namespace Ray\AuraSqlModule;

use Aura\Sql\Profiler\Profiler;
use DomainException;
use PDOException;
use PHPUnit\Framework\TestCase;
use Ray\AuraSqlModule\Exception\RollbackException;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use RuntimeException;
use TypeError;

class TransactionalRollbackTest extends TestCase
{
    private FakeTransactionalService $service;
    private FakeTransactionalOuter $outer;

    protected function setUp(): void
    {
        $injector = new Injector(new class extends AbstractModule {
            protected function configure(): void
            {
                $this->install(new AuraSqlModule('sqlite::memory:'));
                $this->bind(FakeTransactionalService::class);
                $this->bind(FakeTransactionalOuter::class);
            }
        });
        $this->service = $injector->getInstance(FakeTransactionalService::class);
        $this->outer = $injector->getInstance(FakeTransactionalOuter::class);
    }

    /** A domain exception keeps its type, so whatever maps it to a status still sees it */
    public function testANonPdoExceptionRollsBackAndArrivesUnchanged(): void
    {
        $thrown = new DomainException('out of stock');
        try {
            $this->service->writeThenThrow($thrown);
            $this->fail('the exception propagates');
        } catch (DomainException $e) {
            $this->assertSame($thrown, $e);
        }

        $this->assertFalse($this->service->pdo->inTransaction());
        $this->assertSame([], $this->service->names());

        $this->service->write('next');
        $this->assertSame(['next'], $this->service->names(), 'the next transaction starts');
    }

    /** A method that ended the transaction itself still gets its own exception back */
    public function testAnExceptionAfterTheMethodEndedTheTransactionArrivesUnchanged(): void
    {
        $thrown = new DomainException('after commit');
        try {
            $this->service->commitThenThrow($thrown);
            $this->fail('the exception propagates');
        } catch (DomainException $e) {
            $this->assertSame($thrown, $e);
        }

        $this->assertFalse($this->service->pdo->inTransaction());
        $this->assertSame(['written'], $this->service->names());
    }

    public function testATypeErrorRollsBack(): void
    {
        try {
            $this->service->writeThenTypeError();
            $this->fail('the error propagates');
        } catch (TypeError) {
        }

        $this->assertFalse($this->service->pdo->inTransaction());
        $this->assertSame([], $this->service->names());
    }

    public function testAPdoExceptionStillArrivesAsRollbackException(): void
    {
        $thrown = new PDOException('constraint');
        try {
            $this->service->writeThenThrow($thrown);
            $this->fail('the exception propagates');
        } catch (RollbackException $e) {
            $this->assertSame($thrown, $e->getPrevious());
        }

        $this->assertFalse($this->service->pdo->inTransaction());
        $this->assertSame([], $this->service->names());
    }

    /** The inner call cannot begin on the same connection, and the outer one does not handle that */
    public function testANestedCallThatFailsToBeginRollsBackTheOuterOne(): void
    {
        try {
            $this->outer->writeAndCallInner();
            $this->fail('the failure propagates');
        } catch (RollbackException) {
        }

        $this->assertFalse($this->service->pdo->inTransaction());
        $this->assertSame([], $this->service->names());
    }

    /** An interceptor rolls back only the transaction it began */
    public function testANestedCallThatFailsToBeginLeavesTheOuterTransactionToItsOwner(): void
    {
        $this->outer->writeAndCatchInner();

        $this->assertFalse($this->service->pdo->inTransaction());
        $this->assertSame(['outer'], $this->service->names());
    }

    /** The caller's own transaction survives the failed begin */
    public function testABeginOnAConnectionWithAnOpenTransactionLeavesItToItsOwner(): void
    {
        $this->service->pdo->beginTransaction();
        $this->service->pdo->perform('INSERT INTO item (name) VALUES (?)', ['owner']);
        try {
            $this->service->write('method');
            $this->fail('the begin fails');
        } catch (RollbackException $e) {
            $this->assertSame('There is already an active transaction', $e->getMessage());
        }

        $this->assertTrue($this->service->pdo->inTransaction());
        $this->service->pdo->commit();
        $this->assertSame(['owner'], $this->service->names());
    }

    /** The profiler logs after the native begin; a logger that throws there leaves a transaction this call began */
    public function testABeginWhoseLoggingFailsRollsBack(): void
    {
        $pdo = $this->service->pdo;
        $profiler = new Profiler(new FakeLogFailure('beginTransaction'));
        $profiler->setActive(true);
        $pdo->setProfiler($profiler);
        try {
            $this->service->write('method');
            $this->fail('the logging failure propagates');
        } catch (RuntimeException $e) {
            $this->assertSame('log store down', $e->getMessage());
        }

        $profiler->setActive(false);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame([], $this->service->names());
    }

    /** A rollback that fails, as on a lost connection, wins and keeps the exception that caused it */
    public function testARollBackThatFailsKeepsTheOriginalExceptionAsPrevious(): void
    {
        $pdo = $this->service->pdo;
        $profiler = new Profiler(new FakeLogFailure('rollBack'));
        $profiler->setActive(true);
        $pdo->setProfiler($profiler);
        $thrown = new DomainException('out of stock');
        try {
            $this->service->writeThenThrow($thrown);
            $this->fail('the rollback failure propagates');
        } catch (RuntimeException $e) {
            $this->assertSame('log store down', $e->getMessage());
            $this->assertSame($thrown, $e->getPrevious());
        }

        $profiler->setActive(false);
        $this->assertSame([], $this->service->names());
    }

    public function testARollBackThatFailsAfterAPdoExceptionKeepsTheRollbackException(): void
    {
        $pdo = $this->service->pdo;
        $profiler = new Profiler(new FakeLogFailure('rollBack'));
        $profiler->setActive(true);
        $pdo->setProfiler($profiler);
        $thrown = new PDOException('constraint');
        try {
            $this->service->writeThenThrow($thrown);
            $this->fail('the rollback failure propagates');
        } catch (RuntimeException $e) {
            $previous = $e->getPrevious();
            $this->assertInstanceOf(RollbackException::class, $previous);
            $this->assertSame($thrown, $previous->getPrevious());
        }

        $profiler->setActive(false);
        $this->assertSame([], $this->service->names());
    }

    public function testMultipleConnectionsRollBackOnANonPdoException(): void
    {
        $db = (new Injector(new FakeMultiDbModule()))->getInstance(FakeMultiDb::class);
        $thrown = new DomainException('out of stock');
        try {
            $db->writeThenThrow($thrown);
            $this->fail('the exception propagates');
        } catch (DomainException $e) {
            $this->assertSame($thrown, $e);
        }

        foreach (['pdo1', 'pdo2', 'pdo3'] as $name) {
            $this->assertFalse($db->pdo($name)->inTransaction(), $name);
        }

        $this->assertSame([[], [], []], $db->read());
    }

    /** A commit that fails on a later connection still rolls back the rest */
    public function testMultipleConnectionsRollBackTheRestWhenALaterCommitFails(): void
    {
        $db = (new Injector(new FakeMultiDbModule()))->getInstance(FakeMultiDb::class);
        try {
            $db->writeAndEndPdo2();
            $this->fail('the commit failure propagates');
        } catch (RollbackException) {
        }

        foreach (['pdo1', 'pdo2', 'pdo3'] as $name) {
            $this->assertFalse($db->pdo($name)->inTransaction(), $name);
        }

        $this->assertSame([], $db->read()[2], 'pdo3 was rolled back');
    }

    public function testMultipleConnectionsRollBackABeginWhoseLoggingFails(): void
    {
        $db = (new Injector(new FakeMultiDbModule()))->getInstance(FakeMultiDb::class);
        $profiler = new Profiler(new FakeLogFailure('beginTransaction'));
        $profiler->setActive(true);
        $db->pdo('pdo2')->setProfiler($profiler);
        try {
            $db->write();
            $this->fail('the logging failure propagates');
        } catch (RuntimeException $e) {
            $this->assertSame('log store down', $e->getMessage());
        }

        $profiler->setActive(false);
        foreach (['pdo1', 'pdo2', 'pdo3'] as $name) {
            $this->assertFalse($db->pdo($name)->inTransaction(), $name);
        }
    }

    /** A connection whose rollback fails does not leave the rest in a transaction */
    public function testMultipleConnectionsRollBackTheRestWhenOneRollBackFails(): void
    {
        $db = (new Injector(new FakeMultiDbModule()))->getInstance(FakeMultiDb::class);
        $profiler = new Profiler(new FakeLogFailure('rollBack'));
        $profiler->setActive(true);
        $db->pdo('pdo1')->setProfiler($profiler);
        $thrown = new DomainException('out of stock');
        try {
            $db->writeThenThrow($thrown);
            $this->fail('the rollback failure propagates');
        } catch (RuntimeException $e) {
            $this->assertSame('log store down', $e->getMessage());
            $this->assertSame($thrown, $e->getPrevious());
        }

        $profiler->setActive(false);
        foreach (['pdo1', 'pdo2', 'pdo3'] as $name) {
            $this->assertFalse($db->pdo($name)->inTransaction(), $name);
        }

        $this->assertSame([[], [], []], $db->read());
    }

    /** A connection that could not begin is not this call's to roll back */
    public function testMultipleConnectionsRollBackWhatBeganWhenALaterOneCannotBegin(): void
    {
        $db = (new Injector(new FakeMultiDbModule()))->getInstance(FakeMultiDb::class);
        $db->pdo('pdo2')->beginTransaction();
        try {
            $db->write();
            $this->fail('the failure propagates');
        } catch (RollbackException) {
        }

        $this->assertFalse($db->pdo('pdo1')->inTransaction(), 'pdo1 began here');
        $this->assertTrue($db->pdo('pdo2')->inTransaction(), 'pdo2 belongs to its owner');
        $this->assertFalse($db->pdo('pdo3')->inTransaction(), 'pdo3 never began');
    }
}
