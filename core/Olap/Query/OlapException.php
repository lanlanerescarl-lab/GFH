<?php
declare(strict_types=1);

namespace Olap\Query;

use RuntimeException;
use Throwable;

/**
 * An error the caller can be told about. It never carries SQL, table names or stack traces in its message:
 * the original database error, when there is one, is only available through getPrevious() for the host's log.
 */
final class OlapException extends RuntimeException
{
    private const STATUS = [
        'validation_failed' => 422, 'unknown_cube' => 422, 'unknown_dimension' => 422, 'unknown_level' => 422,
        'unknown_measure' => 422, 'not_conformed' => 422, 'not_available_in_group' => 422, 'date_range_required' => 422,
        'date_range_too_large' => 422, 'cannot_drill_down' => 422, 'cannot_roll_up' => 422, 'export_too_large' => 422,
        'forbidden' => 403, 'timeout' => 504, 'all_sources_unavailable' => 503, 'refresh_in_progress' => 409,
        'internal_error' => 500,
    ];

    /** @param array<string,string> $fields */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function httpStatus(): int
    {
        return self::statusFor($this->errorCode);
    }

    public static function statusFor(string $code): int
    {
        return self::STATUS[$code] ?? 500;
    }

    /** @return array{ok:false, error:array{code:string, message:string, fields:array<string,string>|\stdClass}} fields is an empty object, not an empty list, when there are none */
    public function toEnvelope(): array
    {
        return ['ok' => false, 'error' => ['code' => $this->errorCode, 'message' => $this->getMessage(), 'fields' => $this->fields === [] ? new \stdClass() : $this->fields]];
    }
}
