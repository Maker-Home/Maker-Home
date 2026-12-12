<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * The refusal of a request whose believed address header holds something that is not an address: what
 * vouched for it is broken, so the request is answered 400 and calls nothing (docs/design.md SEC-54).
 */
final readonly class MalformedAddress
{
    /** What the refusal is called, as the API names the same refusal. */
    public const string CODE = 'invalidArgument';

    /**
     * @param  string  $headerName  The header that held it.
     */
    public function __construct(public string $headerName) {}
}
