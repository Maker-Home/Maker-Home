<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A nullable field of a resource that is not a person's, written by leaving it out when it is null: the
 * contract lists it as not required, and gives it no null. `#[MayBeLeftOut] public ?string $body`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class MayBeLeftOut {}
