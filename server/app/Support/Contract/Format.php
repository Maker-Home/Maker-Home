<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Contract\StringFormat;

/**
 * What a text field of a resource class holds (the contract's `format`), on the property, where its PHP
 * type `string` alone does not say: `#[Format(StringFormat::Date)] public string $startedOn`. On a list of
 * text it says what each item holds: `#[Format(StringFormat::Uri)] public array $returnAddresses`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Format
{
    /**
     * @param  StringFormat  $format  What the text holds.
     */
    public function __construct(public StringFormat $format) {}
}
