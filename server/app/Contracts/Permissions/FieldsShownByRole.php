<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * What the answer writer tells the permissions part once an answer is written (docs/design.md PRM-8):
 * which classes of another person's fields it let into the answer, so the roles that showed them are
 * stamped as used. Asking which classes a caller may see stamps nothing; only a field that left in an
 * answer is a use, so a role is not marked as used by a read of one's own records. The permissions part
 * binds the one real answer; until it does, nothing is stamped.
 */
interface FieldsShownByRole
{
    /**
     * Note that an answer to the caller carried fields of these classes of one person.
     *
     * @param  Caller  $caller  Who was answered.
     * @param  PublicId  $personId  Whose fields they were.
     * @param  list<VisibilityClass>  $classes  The classes of the fields written, each once.
     */
    public function recordShown(Caller $caller, PublicId $personId, array $classes): void;
}
