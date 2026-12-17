<?php

declare(strict_types=1);

namespace Shopify\App\Types;

/**
 * Decoded ID token information
 */
readonly class IdToken
{
    public function __construct(
        public bool $exchangeable,
        public string $token,
        public array $claims,
    ) {
    }

    /**
     * What print_r() and var_dump() show. The ID token is shown as [REDACTED].
     */
    public function __debugInfo(): array
    {
        return [
            'exchangeable' => $this->exchangeable,
            'token' => '[REDACTED]',
            'claims' => $this->claims,
        ];
    }
}
