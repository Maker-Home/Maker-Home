<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Support\Api\Page;

/**
 * A whole field of a record that its read gives and a row of a list leaves out (docs/design.md R581,
 * R585): a list of what is so now, or a field that needs a statement of its own that cannot serve a
 * whole page. `#[ReadAlone] public array $roles`.
 *
 * Its PHP type may be null where it was not read, so a row is built with it null: what the answer holds
 * is its `@var`, which the contract writes. The answer writer leaves it out of every item of a page of a
 * list ({@see Page}) without reading it; everywhere else it is written as any other
 * field, and null where its `@var` holds no null is a mistake. The contract marks it `x-readAlone` and
 * never lists it as required, since a row does not carry it. A field that is always there
 * ({@see AlwaysPresent}) is never read alone.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class ReadAlone {}
