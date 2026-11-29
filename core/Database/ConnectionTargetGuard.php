<?php

declare(strict_types=1);

namespace Gfh\Core\Database;

use Gfh\Core\Config\Config;

/**
 * Validates that a database connection target is safe to connect to from the web application.
 *
 * Always enforces PostgreSQL port 5432. In production (Config::isProduction()), also resolves the
 * hostname and refuses any target that fails to resolve or resolves to any non-public IP address
 * (loopback, private, link-local including 169.254.0.0/16, unique-local IPv6 fc00::/7, link-local
 * IPv6 fe80::/10, unspecified, CGNAT, multicast, or reserved ranges). Outside production, only the
 * port rule applies so local and test databases on 127.0.0.1 or localhost continue to work.
 */
final class ConnectionTargetGuard
{
    public const ALLOWED_PORT = 5432;

    /**
     * @param (\Closure(string): list<string>)|null $resolver optional DNS resolver used in tests
     */
    public function __construct(
        private readonly Config $config,
        private readonly ?\Closure $resolver = null,
    ) {
    }

    /**
     * Returns a safe user-facing error message when the target is refused, or null when allowed.
     * Never repeats the host, IP, or connection URL.
     */
    public function check(ConnectionString $connection): ?string
    {
        if ($connection->port !== self::ALLOWED_PORT) {
            return 'The database connection must use port 5432.';
        }

        if (!$this->config->isProduction()) {
            return null;
        }

        $addresses = $this->resolveAddresses($connection->host);
        if ($addresses === []) {
            return 'The database host could not be resolved to a public address.';
        }

        foreach ($addresses as $address) {
            if (!self::isPublicIp($address)) {
                return 'The database host must resolve only to public IP addresses in production.';
            }
        }

        return null;
    }

    /** @throws \InvalidArgumentException when the target violates the port or public-address rules */
    public function assertAllowed(ConnectionString $connection): void
    {
        $error = $this->check($connection);
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }
    }

    /**
     * Returns true only when $ip is a valid public IPv4 or IPv6 address (never loopback, private,
     * link-local, unique-local, unspecified, CGNAT, multicast, or IPv4-mapped non-public).
     */
    public static function isPublicIp(string $ip): bool
    {
        $trimmed = trim($ip);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $binary = @inet_pton($trimmed);
        if (!is_string($binary)) {
            return false;
        }

        $length = strlen($binary);
        if ($length === 4) {
            return self::isPublicIpv4Binary($binary, $trimmed);
        }

        if ($length === 16) {
            return self::isPublicIpv6Binary($binary, $trimmed);
        }

        return false;
    }

    /** @return list<string> */
    private function resolveAddresses(string $host): array
    {
        $trimmed = trim($host);
        if ($trimmed === '') {
            return [];
        }

        if (filter_var($trimmed, FILTER_VALIDATE_IP) !== false) {
            return [$trimmed];
        }

        if ($this->resolver !== null) {
            $resolved = ($this->resolver)($trimmed);

            return array_values(array_filter(
                $resolved,
                static fn (mixed $item): bool => is_string($item) && trim($item) !== '',
            ));
        }

        $addresses = [];
        $records = @dns_get_record($trimmed, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $addresses[] = $record['ip'];
                }
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        if ($addresses === []) {
            $ipv4 = @gethostbynamel($trimmed);
            if (is_array($ipv4)) {
                foreach ($ipv4 as $ip) {
                    if (is_string($ip) && $ip !== '') {
                        $addresses[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    private static function isPublicIpv4Binary(string $binary, string $ip): bool
    {
        $a = ord($binary[0]);
        $b = ord($binary[1]);

        // Unspecified (0.0.0.0/8), private RFC 1918 (10/8, 172.16/12, 192.168/16),
        // CGNAT (100.64/10), loopback (127/8), link-local (169.254/16), multicast/reserved (224+/4).
        if (
            $a === 0
            || $a === 10
            || ($a === 100 && $b >= 64 && $b <= 127)
            || $a === 127
            || ($a === 169 && $b === 254)
            || ($a === 172 && $b >= 16 && $b <= 31)
            || ($a === 192 && $b === 168)
            || $a >= 224
        ) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function isPublicIpv6Binary(string $binary, string $ip): bool
    {
        // Unspecified (::/128) and loopback (::1/128).
        $zeroPrefix15 = str_repeat("\x00", 15);
        if (str_starts_with($binary, $zeroPrefix15)) {
            $last = ord($binary[15]);
            if ($last === 0 || $last === 1) {
                return false;
            }
        }

        // IPv4-mapped IPv6 (::ffff:0:0/96): judge by the embedded IPv4 address.
        $v4MappedPrefix = str_repeat("\x00", 10) . "\xff\xff";
        if (str_starts_with($binary, $v4MappedPrefix)) {
            $v4Binary = substr($binary, 12, 4);
            $v4String = @inet_ntop($v4Binary);

            return is_string($v4String) && self::isPublicIpv4Binary($v4Binary, $v4String);
        }

        $first = ord($binary[0]);
        $second = ord($binary[1]);

        // Unique-local fc00::/7, link-local fe80::/10, multicast ff00::/8.
        if (
            ($first & 0xfe) === 0xfc
            || ($first === 0xfe && ($second & 0xc0) === 0x80)
            || $first === 0xff
        ) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
