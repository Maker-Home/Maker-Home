<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A sample of a JSON body, said once beside what declares the body (docs/design.md API-9): on a form
 * request for the body it takes, and on a resource class for the answer it is. The contract writes it as
 * the schema's `examples`, for the served documentation to show, and a test holds every example to its
 * schema. It holds placeholder values only: addresses at `example.org`, names that name nobody.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Example
{
    /**
     * @param  array<string, mixed>  $value  The body, as its fields.
     */
    public function __construct(public array $value) {}
}
