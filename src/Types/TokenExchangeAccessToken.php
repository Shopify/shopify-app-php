<?php

declare(strict_types=1);

namespace Shopify\App\Types;

/**
 * Access token from token exchange
 * Includes refreshToken fields
 */
readonly class TokenExchangeAccessToken
{
    public function __construct(
        public string $accessMode,
        public string $shop,
        public string $token,
        public ?string $expires,
        public string $scope,
        public ?string $refreshToken,
        public ?string $refreshTokenExpires,
        public ?array $user,
    ) {
    }

    /**
     * What print_r() and var_dump() show. The access token and refresh token are shown as [REDACTED].
     */
    public function __debugInfo(): array
    {
        return [
            'accessMode' => $this->accessMode,
            'shop' => $this->shop,
            'token' => '[REDACTED]',
            'expires' => $this->expires,
            'scope' => $this->scope,
            'refreshToken' => $this->refreshToken === null ? null : '[REDACTED]',
            'refreshTokenExpires' => $this->refreshTokenExpires,
            'user' => $this->user,
        ];
    }
}
