<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Config\Config;
use Gfh\Core\Database\Database;
use Gfh\Core\Repository\MembershipRepository;
use Gfh\Core\Repository\OrganizationReaderRepository;
use Gfh\Core\Repository\PermissionRepository;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Service\OlapHostService;
use Gfh\Core\Service\OrganizationReaderFactory;
use Gfh\Core\Service\PermissionService;
use Gfh\Core\Support\GfhOlapConnectionProvider;
use Gfh\Core\Support\Logger;
use Gfh\Core\Tenancy\Organization;
use Gfh\Core\Tenancy\Tenant;
use PHPUnit\Framework\TestCase;

final class OlapIntegrationUnitTest extends TestCase
{
    public function testGroupPermissionCallbackAllowsReadAndExportButRefusesRefreshAndDrillThrough(): void
    {
        if (!class_exists(\Olap\Api\OlapApi::class)) {
            $this->markTestSkipped('OLAP core classes are not installed into core/Olap yet.');
        }

        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE organizations (id TEXT, slug TEXT, name TEXT, short_name TEXT, status TEXT, migration_version INT, template_version INT, branding TEXT, created_at TEXT, updated_at TEXT, reader_connection_encrypted TEXT)');

        $logger = new Logger(sys_get_temp_dir() . '/gfh-olap-test.log', 'error');
        $host = new OlapHostService(
            dirname(__DIR__, 2) . '/core/Olap/olap-catalog.json',
            new SuperAdminOrganizationRepository($pdo),
            new OrganizationReaderFactory(new OrganizationReaderRepository($pdo), new Config([]), $logger),
            new PermissionService(new MembershipRepository($pdo), new PermissionRepository($pdo)),
            $logger,
        );

        $superAdmin = new StaffUser('u1', 'Super Admin', 'sa@example.test', 'super_admin', 'active');
        $can = $host->permissionCallback($superAdmin, null);

        $this->assertTrue($can('olap.view'));
        $this->assertTrue($can('olap.group'));
        $this->assertTrue($can('olap.export'));
        $this->assertTrue($can('olap.cube.sales'));
        $this->assertFalse($can('olap.refresh'));
        $this->assertFalse($can('olap.drill_through'));
    }

    public function testOrgPermissionCallbackBlocksGroupMode(): void
    {
        if (!class_exists(\Olap\Api\OlapApi::class)) {
            $this->markTestSkipped('OLAP core classes are not installed into core/Olap yet.');
        }

        $pdo = new \PDO('sqlite::memory:');
        $config = new Config([]);
        $logger = new Logger(sys_get_temp_dir() . '/gfh-olap-test.log', 'error');
        $host = new OlapHostService(
            dirname(__DIR__, 2) . '/core/Olap/olap-catalog.json',
            new SuperAdminOrganizationRepository($pdo),
            new OrganizationReaderFactory(new OrganizationReaderRepository($pdo), $config, $logger),
            new PermissionService(new MembershipRepository($pdo), new PermissionRepository($pdo)),
            $logger,
        );

        $org = new Organization('o1', 'fnb', 'Food & Beverages', 'FNB', 'active', '', 'public', [], [], 7, '1.0');
        $tenant = new Tenant($org, new Database($config), null, $pdo);
        $viewer = new StaffUser('u2', 'Viewer', 'viewer@example.test', 'group_viewer', 'active');
        $can = $host->permissionCallback($viewer, $tenant);

        $this->assertFalse($can('olap.group'));
    }

    public function testProviderClassExists(): void
    {
        $this->assertTrue(class_exists(GfhOlapConnectionProvider::class));
    }
}
