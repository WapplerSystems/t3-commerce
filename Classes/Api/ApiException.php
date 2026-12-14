<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Api;

/** An answer other than 2xx, as application/problem+json (RFC 9457): status, title, detail, optional field errors. */
final class ApiException extends \RuntimeException
{
    /** @param array<string, string> $errors field => message */
    public function __construct(public readonly int $status, public readonly string $title, string $detail = '', public readonly array $errors = [])
    {
        parent::__construct($detail);
    }
}
