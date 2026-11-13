<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A field of a person's record that every caller of every operation answering the record sees, so it is
 * always there and the contract lists it as required: `#[Visibility(VisibilityClass::Name)]
 * #[AlwaysPresent] public string $name`. The answer writer still leaves a field out when the caller may
 * not see its visibility class; the answer check of every test holds this declaration to what is sent.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class AlwaysPresent {}
