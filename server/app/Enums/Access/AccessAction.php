<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * What the caller of the access check is doing (docs/design.md ACC-8, ACC-14): a credential was scanned
 * and the door opens or the machine starts on the answer, or the caller asks what the answer is and acts
 * on nothing. The access record keeps it with every check, and what counts visits reads `start` alone
 * (ACC-13).
 */
enum AccessAction: string
{
    /** A credential was scanned: the check is recorded, and the caller acts on the answer. */
    case Start = 'start';

    /** The caller asks, by a credential or by a person at a tool or an area: the check is decided and recorded, and nothing else happens. */
    case Ask = 'ask';
}
