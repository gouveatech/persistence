<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Exception;

use Throwable;

/** The operation failed and restoring the previous state also failed. `getPrevious()` is the original failure. */
final class TransactionRollbackException extends PersistenceException
{
    public function __construct(string $message, Throwable $failure, public readonly Throwable $rollbackFailure)
    {
        parent::__construct($message, 0, $failure);
    }
}
