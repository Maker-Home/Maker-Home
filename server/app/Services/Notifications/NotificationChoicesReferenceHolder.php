<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references to people of what they chose about notifications, for a merge (docs/design.md MEM-14,
 * NTF-3, MSG-9): every choice moves to the person kept but one of a notification the kept person chose
 * for already, which is removed; every consent to texts moves, the merged person's standing one withdrawn
 * first where the kept person holds one. Nothing refuses a merge.
 */
final readonly class NotificationChoicesReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  NotificationPreferenceRepository  $preferences  The choices.
     * @param  TextConsentRepository  $consents  The consents to texts.
     */
    public function __construct(
        private NotificationPreferenceRepository $preferences,
        private TextConsentRepository $consents,
    ) {}

    /**
     * Nothing here refuses a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the choices and the consents.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->preferences->moveForMerge($merge);
        $this->consents->moveForMerge($merge);
    }
}
