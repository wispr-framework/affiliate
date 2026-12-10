<?php

declare(strict_types=1);

namespace Wispr\Affiliate;

/** A stable code, so a caller can react without reading a message. */
final class AffiliateError extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $fix = null,
    ) {
        parent::__construct($message);
    }
}
