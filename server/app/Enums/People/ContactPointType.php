<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * What type of address a contact point is (MEM-13).
 *
 * A person's account at a chat transport is no case here: the messages part keeps it, with the transport
 * it is at.
 */
enum ContactPointType: string
{
    /** An email address. The only type a person signs in with (MEM-20). */
    case Email = 'email';

    /** A telephone number, as the person wrote it. */
    case Phone = 'phone';

    /**
     * The type in the words a name in the trail gives it, lower case: "Email address for messages" (AUD-7).
     */
    public function words(): string
    {
        return match ($this) {
            self::Email => 'email address',
            self::Phone => 'phone number',
        };
    }
}
