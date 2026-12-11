<?php

declare(strict_types=1);

namespace Gfh\Core\Support;

use Gfh\Core\Repository\SuperAdminOrganizationRepository;
use Gfh\Core\Service\OrganizationReaderFactory;
use Olap\Multi\ConnectionProvider;
use RuntimeException;

/**
 * Exposes active GFH organizations and their read-only gfh_reader PDO connections
 * to the OLAP MultiOrgService. Never touches operational tables or connection_encrypted.
 */
final class GfhOlapConnectionProvider implements ConnectionProvider
{
    /** @var list<array{slug: string, name: string}>|null */
    private ?array $cachedOrganizations = null;

    public function __construct(
        private readonly SuperAdminOrganizationRepository $organizations,
        private readonly OrganizationReaderFactory $readers,
    ) {
    }

    /** @return list<array{slug: string, name: string}> */
    public function organizations(): array
    {
        if ($this->cachedOrganizations !== null) {
            return $this->cachedOrganizations;
        }

        $out = [];
        foreach ($this->organizations->list(null, 'active') as $org) {
            $out[] = [
                'slug' => (string) $org['slug'],
                'name' => (string) $org['name'],
            ];
        }

        return $this->cachedOrganizations = $out;
    }

    public function connect(string $slug): \PDO
    {
        $result = $this->readers->open($slug);
        if (($result['pdo'] ?? null) instanceof \PDO) {
            return $result['pdo'];
        }

        throw new RuntimeException('Organization reader connection is unavailable.');
    }
}
