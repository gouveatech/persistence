<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Exception\InvalidConnectionConfigurationException;
use GouveaTech\Persistence\Exception\TenantConnectionNotConfiguredException;
use GouveaTech\Persistence\Tenancy\TenantConnectionResolver;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;

final class TenantConnectionResolverTest extends PersistenceTestCase
{
    public function test_connection_mapping_preserves_typed_tenant_ids(): void
    {
        $registry = new ConnectionRegistry(new ConnectionFactory([
            'integer_tenant' => ConnectionConfig::sqlite(':memory:'),
            'text_tenant' => ConnectionConfig::sqlite(':memory:'),
        ], 'integer_tenant'));

        try {
            $resolver = new TenantConnectionResolver($registry, [
                'integer:42' => 'integer_tenant',
                'text:42' => 'text_tenant',
            ]);
            $integer = $resolver->connectionFor(new TenantContext(new Tenant(TenantId::fromInteger(42))));
            $text = $resolver->connectionFor(new TenantContext(new Tenant(TenantId::fromText('42'))));

            self::assertNotSame($integer, $text);
        } finally {
            $registry->close();
        }
    }

    public function test_unmapped_tenant_fails_without_echoing_the_tenant_id(): void
    {
        $registry = $this->sqliteRegistry();

        try {
            $resolver = new TenantConnectionResolver($registry, []);
            try {
                $resolver->connectionFor(new TenantContext(new Tenant(TenantId::fromText('private-tenant-id'))));
                self::fail('An unmapped tenant unexpectedly received a connection.');
            } catch (TenantConnectionNotConfiguredException $failure) {
                self::assertSame('No database connection is configured for this tenant.', $failure->getMessage());
                self::assertStringNotContainsString('private-tenant-id', $failure->getMessage());
            }
        } finally {
            $registry->close();
        }
    }

    public function test_tenant_map_rejects_non_canonical_ids_and_unknown_connections(): void
    {
        $registry = $this->sqliteRegistry();

        try {
            try {
                new TenantConnectionResolver($registry, ['not-canonical-id' => 'default']);
                self::fail('A non-canonical tenant ID was accepted.');
            } catch (InvalidConnectionConfigurationException) {
            }

            $this->expectException(InvalidConnectionConfigurationException::class);
            new TenantConnectionResolver($registry, ['integer:42' => 'not_configured']);
        } finally {
            $registry->close();
        }
    }
}
