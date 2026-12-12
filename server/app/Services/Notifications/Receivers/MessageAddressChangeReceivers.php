<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;

/**
 * Who a changed address for messages tells (docs/design.md MSG-2, SEC-14): the person, as
 * {@see PersonOfHook} tells them, at the new address and at the address they sign in with, but only for
 * a change of the person's details that changed their email address. A session can change that address
 * with no reauthentication and no confirmation, so the sign-in address hears of it.
 */
final readonly class MessageAddressChangeReceivers implements NotificationReceivers
{
    /** The field of a person's details that the email address is. */
    public const string EMAIL = 'email';

    /**
     * @param  PersonOfHook  $person  Tells the person.
     */
    public function __construct(private PersonOfHook $person) {}

    /**
     * The person, when their email address changed; nobody otherwise.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        return in_array(self::EMAIL, $hook->changedFields, true) ? $this->person->getTargets($entry, $hook) : [];
    }
}
