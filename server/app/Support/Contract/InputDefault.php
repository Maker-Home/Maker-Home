<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * What a field of an operation's input is taken to be when it is left out, said once on the form request
 * beside its rules (docs/design.md API-1): `#[InputDefault('dryRun', true)]`. The form request's getter
 * reads it through {@see self::of()}, and the contract writes it as the field's `default`, so the value
 * the server takes and the value a client is told are one declaration. The generator stops at one that
 * names a field the rules do not declare at the top of the input, a field that must be sent, or a value
 * that is not of the field's type.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class InputDefault
{
    /**
     * @param  string  $field  A field at the top of the query or the body, by its name.
     * @param  string|int|float|bool  $value  What the field is taken to be when it is left out.
     */
    public function __construct(
        public string $field,
        public string|int|float|bool $value,
    ) {}

    /**
     * The default a form request declares for one of its fields.
     *
     * @param  class-string  $request  The form request.
     * @param  string  $field  The field.
     *
     * @throws \LogicException When the request declares none for it.
     */
    public static function of(string $request, string $field): string|int|float|bool
    {
        foreach ((new \ReflectionClass($request))->getAttributes(self::class) as $attribute) {
            $declared = $attribute->newInstance();
            if ($declared->field === $field) {
                return $declared->value;
            }
        }
        throw new \LogicException("{$request} declares no default for {$field}.");
    }
}
