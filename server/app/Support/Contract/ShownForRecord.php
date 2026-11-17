<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A resource with a field shown only with a permission ({@see ShownWith}): it names the record that
 * permission is asked of. A resource made without one gives none of those fields.
 */
interface ShownForRecord
{
    /**
     * The record the permission of a field shown with one is asked of; null where the resource names none.
     */
    public function shownFor(): ?object;
}
