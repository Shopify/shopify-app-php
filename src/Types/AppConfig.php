<?php

declare(strict_types=1);

namespace Shopify\App\Types;

readonly class AppConfig
{
    public function __construct(
        public string $clientId,
        public string $clientSecret,
        public ?string $oldClientSecret = null,
    ) {
    }

    /**
     * What print_r() and var_dump() show. The client secrets are shown as [REDACTED].
     */
    public function __debugInfo(): array
    {
        return [
            'clientId' => $this->clientId,
            'clientSecret' => '[REDACTED]',
            'oldClientSecret' => $this->oldClientSecret === null ? null : '[REDACTED]',
        ];
    }
}
