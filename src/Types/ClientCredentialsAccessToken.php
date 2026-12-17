<?php

declare(strict_types=1);

namespace Shopify\App\Types;

/**
 * Access token from client credentials exchange
 * Does NOT include refreshToken fields
 */
readonly class ClientCredentialsAccessToken
{
    public function __construct(
        public string $accessMode,  // Always 'offline'
        public string $shop,
        public string $token,
        public ?string $expires,
        public string $scope,
        public ?array $user,  // Always null for client credentials
    ) {
    }

    /**
     * What print_r() and var_dump() show. The access token is shown as [REDACTED].
     */
    public function __debugInfo(): array
    {
        return [
            'accessMode' => $this->accessMode,
            'shop' => $this->shop,
            'token' => '[REDACTED]',
            'expires' => $this->expires,
            'scope' => $this->scope,
            'user' => $this->user,
        ];
    }
}
