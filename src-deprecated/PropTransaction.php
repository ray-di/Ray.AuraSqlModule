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
        try {
            // Only connections that began here are rolled back
            foreach ($transactional->value as $prop) {
                $transactions[] = $this->begin($object, $prop);
            }
            $result = $invocation->proceed();
            foreach ($transactions as $db) {
                $db->commit();
            }
        } catch (\PDOException $e) {
            $this->rollBack($transactions);
            throw new RollbackException($e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            $this->rollBack($transactions);
            throw $e;
        }

        return $result;
    }

    /**
     * @param list<ExtendedPdoInterface> $transactions
     */
    private function rollBack(array $transactions) : void
    {
        foreach ($transactions as $db) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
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
    private function begin($object, $prop) : ExtendedPdoInterface
    {
        try {
            $ref = new \ReflectionProperty($object, $prop);
        } catch (\ReflectionException $e) {
            throw new InvalidTransactionalPropertyException($prop, 0, $e);
        }
        $ref->setAccessible(true);
        $db = $ref->getValue($object);
        $db->beginTransaction();

        return $db;
    }
}
