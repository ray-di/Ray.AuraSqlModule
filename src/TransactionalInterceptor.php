<?php

declare(strict_types=1);

namespace Ray\AuraSqlModule;

use Aura\Sql\ExtendedPdoInterface;
use Override;
use PDOException;
use Ray\Aop\MethodInterceptor;
use Ray\Aop\MethodInvocation;
use Ray\AuraSqlModule\Annotation\Transactional;
use Ray\AuraSqlModule\Exception\RollbackException;
use Throwable;

use function count;

final class TransactionalInterceptor implements MethodInterceptor
{
    public function __construct(private ?ExtendedPdoInterface $pdo = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function invoke(MethodInvocation $invocation)
    {
        $method = $invocation->getMethod();
        $transactional = $method->getAnnotation(Transactional::class);
        if ($transactional instanceof Transactional && count((array) $transactional->value) > 1) {
            return (new PropTransaction())($invocation, $transactional);
        }

        if (! $this->pdo instanceof ExtendedPdoInterface) {
            return $invocation->proceed();
        }

        // A transaction that was already open belongs to its owner, even when this begin fails on it
        $ownsTransaction = ! $this->pdo->inTransaction();
        try {
            $this->pdo->beginTransaction();
            $result = $invocation->proceed();
            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($ownsTransaction) {
                $this->rollBack($this->pdo);
            }

            throw new RollbackException($e->getMessage(), 0, $e);
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                $this->rollBack($this->pdo);
            }

            throw $e;
        }

        return $result;
    }

    private function rollBack(ExtendedPdoInterface $pdo): void
    {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
