<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

/**
 * Thrown when an organization reader connection cannot be decrypted, validated, or opened.
 *
 * Carries only a fixed safe message and the underlying exception class name — never the raw
 * PDO/driver exception message or previous exception, which could contain a DSN or password.
 */
final class OrganizationReaderException extends \RuntimeException
{
    public function __construct(
        string $safeMessage,
        public readonly string $causeClass,
    ) {
        parent::__construct($safeMessage);
    }
}
