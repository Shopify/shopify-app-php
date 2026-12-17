<?php

declare(strict_types=1);

namespace Shopify\App\Types;

readonly class LogWithReq
{
    public function __construct(
        public string $code,
        public string $detail,
        public array $req,
        /** The secret that matched a verified request: "clientSecret" or "oldClientSecret". Null in every other result. */
        public ?string $secretUsed = null,
    ) {
    }
}
