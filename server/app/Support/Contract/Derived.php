<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Support\Api\RecordTag;

/**
 * A field worked out at each read, from the clock or from other records (docs/design.md P6, API-26): a
 * standing, whether a waiver is current, seats left, an age, whether an audience can still be chosen.
 * `#[Derived] public bool $current`.
 *
 * The answer writer leaves a marked field out of the record's version tag ({@see RecordTag}) and nowhere
 * else: it is written as any other field, and the contract describes it as any other. So a record's tag
 * moves when what was saved moves, and not when the clock or another record does. No save sets or undoes
 * such a field.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Derived {}
