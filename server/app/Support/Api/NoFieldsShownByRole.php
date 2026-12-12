<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\Permissions\FieldsShownByRole;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\PublicId;

/**
 * What the answer writer tells of the fields it wrote, until the permissions part binds its own: nothing
 * is stamped, since no role is counted.
 */
final readonly class NoFieldsShownByRole implements FieldsShownByRole
{
    /**
     * Nothing is stamped.
     *
     * @param  Caller  $caller  Who was answered.
     * @param  PublicId  $personId  Whose fields they were.
     * @param  list<VisibilityClass>  $classes  The classes written.
     */
    #[\Override]
    public function recordShown(Caller $caller, PublicId $personId, array $classes): void {}
}
