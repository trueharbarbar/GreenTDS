<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Security;

/**
 * The authenticated caller of the current request.
 */
final class Principal
{
    /** @param list<string> $scopes */
    public function __construct(
        public readonly string $tokenId,
        public readonly string $tokenName,
        public readonly array $scopes,
        public readonly ?int $expiresAt,
        public readonly string $ip,
    ) {
    }

    public function can(string $scope): bool
    {
        return Scopes::allows($this->scopes, $scope);
    }
}
