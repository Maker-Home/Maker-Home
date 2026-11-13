<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Enums\People\NotWorkingReason;

/**
 * The do-not-send list (docs/design.md MSG-6): the addresses a transport reported as failing for good or
 * whose owner complained. Every later send obeys it, and a person's record shows the contact point as
 * not working by asking it.
 */
interface DoNotSend
{
    /**
     * Why an address is on the list, ignoring case; null when it is not.
     *
     * @param  string  $address  An email address, or a transport's own id for a chat account.
     */
    public function reasonFor(string $address): ?NotWorkingReason;
}
