<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Exception;

use Throwable;

/**
 * The transaction WAS committed, but at least one after-commit callback failed. Do not retry the transaction:
 * its writes are durable. `result` is what the transaction returned; `failures` are the callback exceptions in
 * registration order (the first is also `getPrevious()`).
 */
final class AfterCommitException extends PersistenceException
{
    /** @param non-empty-list<Throwable> $failures */
    public function __construct(public readonly mixed $result, public readonly array $failures)
    {
        parent::__construct(
            sprintf('The transaction was committed, but %d after-commit callback(s) failed.', count($failures)),
            0,
            $failures[0],
        );
    }
}
