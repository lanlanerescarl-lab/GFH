<?php

declare(strict_types=1);

namespace Gfh\Core\Repository;

/**
 * Dedicated core-database repository for organizations.reader_connection_encrypted.
 *
 * Kept separate from OrganizationRepository and SuperAdminOrganizationRepository so no
 * general organization query selects reader_connection_encrypted by accident, and this
 * repository never selects connection_encrypted.
 */
final class OrganizationReaderRepository
{
    public function __construct(private readonly \PDO $core)
    {
    }

    /**
     * Fetches safe organization metadata by slug (never selects any encrypted connection column).
     *
     * @return array{id: string, slug: string, name: string, status: string}|null
     */
    public function findOrganizationBySlug(string $slug): ?array
    {
        $statement = $this->core->prepare(
            'SELECT id, slug, name, status FROM organizations WHERE slug = :slug',
        );
        $statement->execute(['slug' => $slug]);
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'status' => (string) $row['status'],
        ];
    }

    /**
     * Fetches the encrypted reader connection string for one organization by slug.
     *
     * @return array{id: string, slug: string, reader_connection_encrypted: ?string}|null
     */
    public function findEncryptedReaderBySlug(string $slug): ?array
    {
        $statement = $this->core->prepare(
            'SELECT id, slug, reader_connection_encrypted FROM organizations WHERE slug = :slug',
        );
        $statement->execute(['slug' => $slug]);
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }

        $encrypted = $row['reader_connection_encrypted'] ?? null;

        return [
            'id' => (string) $row['id'],
            'slug' => (string) $row['slug'],
            'reader_connection_encrypted' => is_string($encrypted) && trim($encrypted) !== '' ? $encrypted : null,
        ];
    }

    /** Stores the base64-encoded SecretBox ciphertext for an organization's reader URL (migrator role only). */
    public function setEncryptedReader(string $organizationId, string $encryptedText): void
    {
        $statement = $this->core->prepare(
            'UPDATE organizations SET reader_connection_encrypted = :reader WHERE id = :id',
        );
        $statement->execute([
            'reader' => $encryptedText,
            'id' => $organizationId,
        ]);
    }

    /** Clears the stored reader connection for an organization (migrator role only). */
    public function clearEncryptedReader(string $organizationId): void
    {
        $statement = $this->core->prepare(
            'UPDATE organizations SET reader_connection_encrypted = NULL WHERE id = :id',
        );
        $statement->execute(['id' => $organizationId]);
    }
}
