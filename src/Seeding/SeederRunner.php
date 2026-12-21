<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Seeding;

use Closure;
use GouveaTech\Persistence\Exception\SeederException;
use GouveaTech\Persistence\Factory\FakeData;
use GouveaTech\Persistence\Transaction\TransactionManager;
use Throwable;

/**
 * Runs seeders in one transaction. Seeders given by class name are created with `new $class()` unless a resolver
 * (for example a container lookup) is supplied. A seeder that calls itself, directly or through others, is refused,
 * as is nesting deeper than 32 levels.
 *
 * Seeders write synthetic data only. Never point a seeder at a production database: the runner cannot tell.
 */
final class SeederRunner
{
    private const MAX_DEPTH = 32;

    /** @var list<string> class names on the current call path */
    private array $stack = [];

    /** @var list<string> */
    private array $ran = [];

    /** @var (Closure(class-string<SeederInterface>): SeederInterface)|null */
    private readonly ?Closure $resolver;

    /** @param (callable(class-string<SeederInterface>): SeederInterface)|null $resolver */
    public function __construct(
        private readonly TransactionManager $transactions,
        private readonly FakeData $fake = new FakeData(),
        ?callable $resolver = null,
    ) {
        $this->resolver = $resolver === null ? null : Closure::fromCallable($resolver);
    }

    /**
     * Run the seeders in order, in one transaction, and return the class names of every seeder that ran
     * (nested ones included), in order.
     *
     * @param SeederInterface|class-string<SeederInterface> ...$seeders
     * @return list<string>
     */
    public function run(SeederInterface|string ...$seeders): array
    {
        if ($this->stack !== []) {
            throw new SeederException('A seeding run is already in progress; use SeedContext::call().');
        }
        if ($seeders === []) {
            return [];
        }

        $this->ran = [];
        $context = new SeedContext($this, $this->transactions, $this->fake);

        try {
            $this->transactions->transaction(function () use ($seeders, $context): void {
                foreach ($seeders as $seeder) {
                    $this->runNested($seeder, $context);
                }
            });
        } finally {
            $this->stack = [];
        }

        return $this->ran;
    }

    /**
     * @internal Used by SeedContext::call().
     * @param SeederInterface|class-string<SeederInterface> $seeder
     */
    public function runNested(SeederInterface|string $seeder, SeedContext $context): void
    {
        $instance = $this->instantiate($seeder);
        $class = $instance::class;

        if (in_array($class, $this->stack, true)) {
            throw new SeederException('Seeder cycle detected: ' . implode(' -> ', [...$this->stack, $class]) . '.');
        }
        if (count($this->stack) >= self::MAX_DEPTH) {
            throw new SeederException('Seeders are nested more than ' . self::MAX_DEPTH . ' levels deep.');
        }

        $this->stack[] = $class;
        try {
            $instance->run($context);
        } finally {
            array_pop($this->stack);
        }
        $this->ran[] = $class;
    }

    /** @param SeederInterface|class-string<SeederInterface> $seeder */
    private function instantiate(SeederInterface|string $seeder): SeederInterface
    {
        if ($seeder instanceof SeederInterface) {
            return $seeder;
        }
        if (!class_exists($seeder) || !is_subclass_of($seeder, SeederInterface::class)) {
            throw new SeederException('A seeder must be a class implementing ' . SeederInterface::class . '.');
        }

        try {
            $instance = $this->resolver === null ? new $seeder() : ($this->resolver)($seeder);
        } catch (Throwable $failure) {
            throw new SeederException('The seeder could not be created.', 0, $failure);
        }
        if (!$instance instanceof $seeder) {
            throw new SeederException('The seeder resolver returned an instance of another class.');
        }

        return $instance;
    }
}
