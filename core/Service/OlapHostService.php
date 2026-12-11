<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Auth\StaffUser;
use Gfh\Core\Http\Request;
use Gfh\Core\Http\Response;
use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Support\GfhOlapConnectionProvider;
use Gfh\Core\Support\Logger;
use Gfh\Core\Tenancy\Tenant;
use Olap\Api\OlapApi;
use Olap\Catalog\Catalog;
use Olap\Catalog\CatalogLoader;
use Olap\Query\Settings;

/**
 * Bridges GFH's catalog, permissions, and database connections to Olap\Api\OlapApi.
 */
final class OlapHostService
{
    /** @var array<string, Catalog> */
    private static array $catalogCache = [];

    public function __construct(
        private readonly string $catalogPath,
        private readonly SuperAdminOrganizationRepository $organizations,
        private readonly OrganizationReaderFactory $readers,
        private readonly PermissionService $permissions,
        private readonly Logger $logger,
    ) {
    }

    public function catalog(): Catalog
    {
        return self::$catalogCache[$this->catalogPath] ??= (new CatalogLoader())->load($this->catalogPath);
    }

    public function groupApi(): OlapApi
    {
        $provider = new GfhOlapConnectionProvider($this->organizations, $this->readers);

        return new OlapApi(
            $this->catalog(),
            'group',
            null,
            $provider,
            new Settings(),
            function (\Throwable $exception): void {
                $this->logger->error('OLAP group query failure.', ['exception' => $exception::class]);
            },
        );
    }

    public function orgApi(Tenant $tenant): OlapApi
    {
        return new OlapApi(
            $this->catalog(),
            'org',
            $tenant->database(),
            null,
            new Settings(),
            function (\Throwable $exception) use ($tenant): void {
                $this->logger->error('OLAP org query failure.', [
                    'organization' => $tenant->organization->slug,
                    'exception' => $exception::class,
                ]);
            },
        );
    }

    /**
     * Maps OLAP permission keys to GFH PermissionService checks.
     *
     * @return \Closure(string, array<string, mixed>): bool
     */
    public function permissionCallback(StaffUser $staff, ?Tenant $tenant = null): \Closure
    {
        $org = $tenant?->organization;

        return function (string $permission) use ($staff, $org): bool {
            if ($org === null) {
                if (in_array($permission, ['olap.view', 'olap.group', 'olap.export'], true) || str_starts_with($permission, 'olap.cube.')) {
                    return $this->permissions->can($staff, null, 'consolidated_reports', 'view');
                }

                return false;
            }

            if ($permission === 'olap.group') {
                return false;
            }
            if ($permission === 'olap.refresh') {
                return $this->permissions->can($staff, $org, 'reports_admin', 'edit');
            }
            if (in_array($permission, ['olap.view', 'olap.drill_through', 'olap.export'], true) || str_starts_with($permission, 'olap.cube.')) {
                return $this->permissions->can($staff, $org, 'reports_admin', 'view');
            }

            return false;
        };
    }

    public function handleApi(OlapApi $api, Request $request, StaffUser $staff, ?Tenant $tenant = null, bool $export = false): Response
    {
        $payload = $request->body();
        if ($export) {
            $payload['action'] = 'export_csv';
        }

        $envelope = $api->handle($payload, $this->permissionCallback($staff, $tenant));
        $status = OlapApi::httpStatus($envelope);

        if ($export && ($envelope['ok'] ?? false) === true && isset($envelope['data']['csv'])) {
            $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) ($envelope['data']['filename'] ?? 'olap-export.csv'));

            return Response::bytes(
                "\xEF\xBB\xBF" . (string) $envelope['data']['csv'],
                'text/csv; charset=UTF-8',
                200,
                ['Content-Disposition' => 'attachment; filename="' . $filename . '"'],
            );
        }

        return Response::json($envelope, $status);
    }
}
