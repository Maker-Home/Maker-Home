<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * What kind of address a contact point is (docs/design.md MEM-13). A chat account is not one yet: it
 * comes with the messages part, with the transport it is at.
 */
enum ContactPointKind: string
{
    /** An email address. The only kind a person signs in with (MEM-20). */
    case Email = 'email';

    /** A telephone number, as the person wrote it. */
    case Phone = 'phone';
}
