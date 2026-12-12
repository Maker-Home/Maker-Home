<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\VisibleOutsideClass;

/**
 * A person's record that was read for its caller with what that caller sees of it (docs/design.md SEC-10,
 * EVT-1): the answer writer takes the classes from it where they were read for a page of people at once,
 * so a page costs the same however many people it holds, and gives a field marked
 * {@see VisibleOutsideClass} whose class the caller does not see where the record says the
 * permission function gave it to them, and leaves out a field the record says is withheld though its class is seen.
 */
interface PersonRecordVisibility extends PersonRecordResource
{
    /**
     * The classes of the person's fields the caller sees, as the permission function answered them when
     * the record was read; null where they were not read with it, and the writer asks.
     *
     * @return ?list<VisibilityClass>
     */
    public function visibleClasses(): ?array;

    /**
     * The fields marked {@see VisibleOutsideClass} that the caller is given though they do
     * not see their class, by the property's name.
     *
     * @return list<string>
     */
    public function visibleOutsideClass(): array;

    /**
     * The fields of a class the caller sees that are left out for them all the same, by the property's name:
     * a field that stands for an operation's answer, such as the address of a read the caller is refused.
     *
     * @return list<string>
     */
    public function withheldInClass(): array;
}
