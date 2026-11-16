<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * What type of address a contact point is (docs/design.md MEM-13). A chat account is not one yet: it
 * comes with the messages part, with the transport it is at.
 */
enum ContactPointType: string
{
    /** An email address. The only type a person signs in with (MEM-20). */
    case Email = 'email';

    /** A telephone number, as the person wrote it. */
    case Phone = 'phone';
}
