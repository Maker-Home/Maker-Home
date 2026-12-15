<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * What an entry of the access record says was done (docs/design.md ACC-8, ACC-14, EVT-39): a credential
 * was scanned and the door opens or the machine starts on the answer, or the caller asks what the answer
 * is and acts on nothing; or a door was kept unlocked by itself for a session, which no caller of the
 * access check can ask for. The access record keeps it with every entry, and what counts visits reads
 * `start` alone (ACC-13).
 */
enum AccessAction: string
{
    /** A credential was scanned: the check is recorded, and the caller acts on the answer. */
    case Start = 'start';

    /** The caller asks, by a credential or by a person at a tool or an area: the check is decided and recorded, and nothing else happens. */
    case Ask = 'ask';

    /** A door was kept unlocked by itself for a session: the entry names the session and until when, and no person. */
    case Unlock = 'unlock';
}
