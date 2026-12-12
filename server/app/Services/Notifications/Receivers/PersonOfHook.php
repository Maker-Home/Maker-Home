<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Models\People\Person;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * The person a hook is about, as its `personId` names them (docs/design.md MSG-2, NTF-9, SEC-14): at
 * every address they have, and at the address they sign in with as well, by email, where that is not
 * the address their messages go to. The address messages go to can be changed by a session with no
 * reauthentication and no confirmation, so the sign-in address, which only a confirmed change moves, is told of
 * every security notice too, and an intruder who redirects one cannot silence the other.
 *
 * A notice of a person's is never sent to whoever caused the hook in the person's place: a hook of this
 * receiver's that names nobody is a defect of its announcer, and is thrown. Nobody is told about a
 * person who no longer stands.
 */
final readonly class PersonOfHook implements NotificationReceivers
{
    /**
     * @param  PersonRepository  $people  Finds the person and the address their messages go to.
     * @param  SignInAddressRepository  $signIns  The address they sign in with.
     * @param  NoticeValues  $values  The values of the notice.
     */
    public function __construct(
        private PersonRepository $people,
        private SignInAddressRepository $signIns,
        private NoticeValues $values,
    ) {}

    /**
     * The person, at every address they have and at their sign-in address.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no person.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? throw new \LogicException("The hook {$hook->name->value} names no person, so the notification {$entry->key} has nobody to tell.");
        $person = $this->people->find($personId);

        return $person === null ? [] : $this->of($person, $this->values->of($person, $hook));
    }

    /**
     * One person's targets: them at every address they have, and their sign-in address when it is not
     * the address their messages go to.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $values  The values of the notice.
     * @return list<NotificationTarget>
     */
    public function of(Person $person, array $values): array
    {
        $targets = [new NotificationTarget(Recipient::person($person), $values)];
        $signIn = $this->signIns->findForPerson($person)?->value;
        if ($signIn !== null && mb_strtolower($signIn) !== mb_strtolower((string) $this->people->getEmail($person)?->value)) {
            $targets[] = new NotificationTarget(Recipient::personAt($person, $signIn), $values);
        }

        return $targets;
    }
}
