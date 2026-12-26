<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * What an entry of the access record says was done (ACC-8, ACC-14, EVT-39): a credential
 * was scanned and the door opens or the machine starts on the answer, or the caller asks what the answer
 * is and acts on nothing; or a reader with a latch asks whether its own place is kept unlocked by itself,
 * for a session or by an admin's unlock, and holds its latch on the answer (EVT-39, HW-16).
 *
 * The access record keeps it with every entry, and what counts visits reads `start` alone (ACC-13).
 */
enum AccessAction: string
{
    /** A credential was scanned: the check is recorded, and the caller acts on the answer. */
    case Start = 'start';

    /** The caller asks, by a credential or by a person at a tool or an area: the check is decided and recorded, and nothing else happens. */
    case Ask = 'ask';

    /** Hardware with a latch asked whether its own place is kept unlocked now, by a session or an admin's unlock: the entry names the cause and until when, and no person. */
    case Unlock = 'unlock';
}
