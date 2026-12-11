<?php
declare(strict_types=1);

namespace Olap\Query;

/** Collects what is wrong with a request so the caller can fix everything in one go. */
final class Problems
{
    /** @var array<string,string> */
    private array $fields = [];
    /** @var array<string,string> */
    private array $codes = [];

    public function add(string $path, string $message, ?string $code = null): void
    {
        if (!isset($this->fields[$path])) {
            $this->fields[$path] = $message;
            if ($code !== null) {
                $this->codes[$path] = $code;
            }
        }
    }

    public function any(): bool
    {
        return $this->fields !== [];
    }

    /** One problem with a specific code (an unknown name) is reported under that code; several under validation_failed. */
    public function throwIfAny(): void
    {
        if ($this->fields === []) {
            return;
        }
        if (count($this->fields) === 1 && count($this->codes) === 1) {
            throw new OlapException((string) array_values($this->codes)[0], (string) array_values($this->fields)[0], $this->fields);
        }
        throw new OlapException('validation_failed', 'The request has problems. Fix the fields listed and try again.', $this->fields);
    }
}
