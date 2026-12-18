<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tenancy;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Multitenant\TenantConnectionResolverInterface;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Exception\InvalidConnectionConfigurationException;
use GouveaTech\Persistence\Exception\TenantConnectionNotConfiguredException;

/** Selects an explicitly mapped DataLayer connection; it does not add row-level tenant predicates. */
final class TenantConnectionResolver implements TenantConnectionResolverInterface
{
    /** @var array<string, string> Canonical typed tenant ID to configured connection name. */
    private readonly array $connectionsByTenant;

    /**
     * Keys use TenantId::canonicalValue(), such as "integer:42" or "text:acme".
     *
     * @param array<array-key, mixed> $connectionsByTenant
     */
    public function __construct(
        private readonly ConnectionRegistry $connections,
        array $connectionsByTenant,
    ) {
        $validated = [];
        foreach ($connectionsByTenant as $tenantId => $connectionName) {
            if (!is_string($tenantId) || preg_match('/\A(?:integer:(?:0|[1-9][0-9]{0,127})|text:[A-Za-z0-9][A-Za-z0-9._-]{0,127})\z/D', $tenantId) !== 1) {
                throw new InvalidConnectionConfigurationException('Tenant connection maps must use canonical typed tenant IDs.');
            }
            if (!is_string($connectionName) || !$connections->hasConfiguredConnection($connectionName)) {
                throw new InvalidConnectionConfigurationException('A tenant connection map references an unknown connection.');
            }
            $validated[$tenantId] = $connectionName;
        }

        $this->connectionsByTenant = $validated;
    }

    public function connectionFor(TenantContext $context): Connection
    {
        $connectionName = $this->connectionsByTenant[$context->tenantId()->canonicalValue()] ?? null;
        if ($connectionName === null) {
            throw new TenantConnectionNotConfiguredException('No database connection is configured for this tenant.');
        }

        return $this->connections->connection($connectionName);
    }

    /** @return array{connectionsByTenant: string} */
    public function __debugInfo(): array
    {
        return ['connectionsByTenant' => '[redacted]'];
    }
}
