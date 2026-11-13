<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A validation rule object that says how the contract writes the value it accepts, for a rule the
 * generator has no translation of: an id, say, is `['$ref' => '#/components/schemas/id']`. The schema
 * given is written as it is, beside what the field's other rules say.
 */
interface DeclaresSchema
{
    /**
     * The value's schema, in OpenAPI 3.1.
     *
     * @return array<string, mixed>
     */
    public function contractSchema(): array;
}
