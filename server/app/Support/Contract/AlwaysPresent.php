<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A field of a person's record that every caller of every operation answering the record sees, so it is
 * always there and the contract lists it as required: `#[AlwaysPresent] public string $name`. Where the
 * caller may not see the field (its visibility class, or a caller not signed in given a person not its own),
 * the record is not given; the answer check of every test holds this declaration to what is sent.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class AlwaysPresent {}
