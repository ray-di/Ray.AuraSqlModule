<?php
namespace Ray\AuraSqlModule;

use Aura\Sql\ExtendedPdoInterface;
use Ray\Aop\MethodInvocation;
use Ray\AuraSqlModule\Annotation\Transactional;
use Ray\AuraSqlModule\Exception\InvalidTransactionalPropertyException;
use Ray\AuraSqlModule\Exception\RollbackException;

/**
 * @deprecated
 */
final class PropTransaction
{
    public function __invoke(MethodInvocation $invocation, Transactional $transactional)
    {
        $object = $invocation->getThis();
        $transactions = [];
        $committed = false;
        try {
            // A connection already in a transaction belongs to its owner and is not rolled back here
            foreach ($transactional->value as $prop) {
                $db = $this->connection($object, $prop);
                if (! $db->inTransaction()) {
                    $transactions[] = $db;
                }
                $db->beginTransaction();
            }
            $result = $invocation->proceed();
            foreach ($transactions as $db) {
                $db->commit();
            }
            $committed = true;
        } catch (\PDOException $e) {
            throw new RollbackException($e->getMessage(), 0, $e);
        } finally {
            // A rollBack() that throws here keeps the exception in flight in its getPrevious() chain
            if (! $committed) {
                $this->rollBack($transactions);
            }
        }

        return $result;
    }

    /**
     * Rolls back every connection, then throws the first failure
     *
     * @param list<ExtendedPdoInterface> $transactions
     */
    private function rollBack(array $transactions) : void
    {
        $failure = null;
        foreach ($transactions as $db) {
            try {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            } catch (\Throwable $e) {
                $failure = $failure ?? $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param object $object the object having pdo
     * @param string $prop   the name of pdo property
     *
     * @throws InvalidTransactionalPropertyException
     *
     * @return \Pdo
     */
    private function connection($object, $prop) : ExtendedPdoInterface
    {
        try {
            $ref = new \ReflectionProperty($object, $prop);
        } catch (\ReflectionException $e) {
            throw new InvalidTransactionalPropertyException($prop, 0, $e);
        }
        $ref->setAccessible(true);

        return $ref->getValue($object);
    }
}
