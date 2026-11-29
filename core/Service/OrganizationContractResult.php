<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

/**
 * Result of reading one org_contract view for a single organization.
 *
 * State values: ok, not_connected, unreachable, contract_mismatch.
 * Labels and messages are fixed safe texts — never a PDO message, DSN, host, password, or ciphertext.
 */
final class OrganizationContractResult
{
    public const STATE_OK = 'ok';
    public const STATE_NOT_CONNECTED = 'not_connected';
    public const STATE_UNREACHABLE = 'unreachable';
    public const STATE_CONTRACT_MISMATCH = 'contract_mismatch';

    public const LABEL_OK = 'Connected';
    public const LABEL_NOT_CONNECTED = 'Not connected';
    public const LABEL_UNREACHABLE = 'Unreachable or paused';
    public const LABEL_CONTRACT_MISMATCH = 'Contract version mismatch';

    public const MESSAGE_NOT_CONNECTED = 'No reader connection is configured for this organization.';
    public const MESSAGE_UNREACHABLE = 'This organization database is currently unreachable or paused.';
    public const MESSAGE_CONTRACT_MISMATCH = 'This organization database reports an unsupported reporting contract version.';

    /**
     * @param array<string, mixed>|list<array<string, mixed>>|null $data
     */
    private function __construct(
        public readonly string $state,
        public readonly string $label,
        public readonly ?string $message,
        public readonly ?array $data,
        public readonly ?string $asOf,
    ) {
    }

    /**
     * @param array<string, mixed>|list<array<string, mixed>> $data
     */
    public static function ok(array $data, ?string $asOf): self
    {
        return new self(self::STATE_OK, self::LABEL_OK, null, $data, $asOf);
    }

    public static function notConnected(): self
    {
        return new self(self::STATE_NOT_CONNECTED, self::LABEL_NOT_CONNECTED, self::MESSAGE_NOT_CONNECTED, null, null);
    }

    public static function unreachable(): self
    {
        return new self(self::STATE_UNREACHABLE, self::LABEL_UNREACHABLE, self::MESSAGE_UNREACHABLE, null, null);
    }

    public static function contractMismatch(?string $asOf = null): self
    {
        return new self(self::STATE_CONTRACT_MISMATCH, self::LABEL_CONTRACT_MISMATCH, self::MESSAGE_CONTRACT_MISMATCH, null, $asOf);
    }

    public function isOk(): bool
    {
        return $this->state === self::STATE_OK;
    }
}
