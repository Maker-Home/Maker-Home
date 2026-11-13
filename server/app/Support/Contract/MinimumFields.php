<?php

declare(strict_types=1);

namespace App\Support\Contract;

use Illuminate\Contracts\Validation\Validator;

/**
 * A JSON body that must carry at least some of its fields (the contract's `minProperties`), on the form
 * request: `#[MinimumFields(1)]` on a change whose every field may be left out, so an empty change is
 * refused. The same declaration is what the contract writes and what the request checks.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class MinimumFields
{
    /**
     * @param  int  $least  How many of the body's declared fields it carries at least.
     */
    public function __construct(public int $least) {}

    /**
     * Refuse a body that carries fewer of its declared fields.
     *
     * @param  Validator  $validator  The validation, which gains an error when the body has too few.
     * @param  array<array-key, mixed>  $body  The body as sent.
     * @param  list<string>  $declared  The rules' keys, of which those without a dot are the body's fields.
     */
    public function check(Validator $validator, array $body, array $declared): void
    {
        $fields = array_filter($declared, static fn (string $key): bool => ! str_contains($key, '.'));
        if (count(array_intersect_key($body, array_flip($fields))) < $this->least) {
            $validator->errors()->add('*', $this->least === 1 ? 'The change names no field.' : "The change names fewer than {$this->least} fields.");
        }
    }
}
