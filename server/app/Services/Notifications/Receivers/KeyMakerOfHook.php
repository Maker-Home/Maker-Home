<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;

/**
 * Who a notice about an integration key tells (docs/design.md MSG-2, NTF-1, PRM-12, R71): the key's
 * maker, who made it or last replaced it, and never the person who caused the hook, so a key revoked by
 * another admin is told to its maker. The hook's `madeByPersonId` names the maker; a hook that does not
 * carry it is answered from the key's own record, which names its maker as it stands. The maker is told
 * as {@see PersonOfHook} tells a person: at every address, and at their sign-in address as well.
 */
final readonly class KeyMakerOfHook implements NotificationReceivers
{
    /**
     * @param  PersonRepository  $people  Finds the maker.
     * @param  IntegrationKeyService  $keys  The key's record.
     * @param  PersonOfHook  $person  Tells one person.
     * @param  NoticeValues  $values  The values of the notice.
     */
    public function __construct(
        private PersonRepository $people,
        private IntegrationKeyService $keys,
        private PersonOfHook $person,
        private NoticeValues $values,
    ) {}

    /**
     * The key's maker.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names neither a maker nor a key.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $makerId = $hook->ids['madeByPersonId'] ?? null;
        if ($makerId === null) {
            $keyId = $hook->ids['integrationKeyId'] ?? throw new \LogicException("The hook {$hook->name->value} names no key, so the notification {$entry->key} has nobody to tell.");
            $makerId = $this->keys->find($keyId)?->made_by_person;
        }
        $maker = $makerId === null ? null : $this->people->find($this->people->resolveMergedIds([$makerId])[$makerId] ?? $makerId);

        return $maker === null ? [] : $this->person->of($maker, $this->values->of($maker, $hook));
    }
}
