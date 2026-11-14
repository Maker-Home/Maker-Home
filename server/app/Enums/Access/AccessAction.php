<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * What the caller of the access check is doing (docs/design.md ACC-8): a credential was scanned, and the
 * door opens or the machine starts on the answer. Asking without a scan comes later, under a permission
 * of its own (ACC-14).
 */
enum AccessAction: string
{
    /** A credential was scanned: the check is recorded, and the caller acts on the answer. */
    case Start = 'start';
}
