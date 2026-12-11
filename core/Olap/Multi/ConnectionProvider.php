<?php
declare(strict_types=1);

namespace Olap\Multi;

use PDO;

/**
 * How the host app gives the module its organization databases. The module never reads the organization registry and
 * never sees connection strings: the host's provider decides which organizations the signed-in user may include, and
 * opens a read-only connection to each (the gfh_reader role).
 */
interface ConnectionProvider
{
    /**
     * The organizations this caller may include in a group query, in the order they should be shown.
     *
     * @return list<array{slug:string, name:string}>
     */
    public function organizations(): array;

    /**
     * Opens a connection to one organization's database. Throws when it cannot (the organization is then reported as
     * unavailable and the others still show).
     */
    public function connect(string $slug): PDO;
}
