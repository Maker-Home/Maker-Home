<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRecords;
use App\Models\Certifications\CertificationHolding;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * The holder a hook of the certifications part is about, as its `personId` names them (docs/design.md
 * CERT-4, CERT-9, NTF-1), with the certification's name and how long it is valid, read as the holding
 * named stands now. Nobody is told about a person who no longer stands, or a holding no longer there.
 */
final readonly class HolderOfCertificationHook implements NotificationReceivers
{
    /** The parameter that names the certification. */
    public const string CERTIFICATION = 'certification';

    /** The parameter that says, as a sentence, until when it is valid. */
    public const string VALID_UNTIL = 'validUntil';

    /**
     * @param  PersonRecords  $people  Finds the holder.
     * @param  CertificationHoldings  $holdings  Finds the holding and where it stands.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     */
    public function __construct(
        private PersonRecords $people,
        private CertificationHoldings $holdings,
        private NoticeValues $values,
    ) {}

    /**
     * The holder, with the certification's name and how long it is valid.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no person or no holding.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? throw new \LogicException("The hook {$hook->name->value} names no person, so the notification {$entry->key} has nobody to tell.");
        $holdingId = $hook->ids['certificationHoldingId'] ?? throw new \LogicException("The hook {$hook->name->value} names no holding.");
        $person = $this->people->find($personId);
        $holding = $this->holdings->record($holdingId);
        if ($person === null || ! $holding instanceof CertificationHolding) {
            return [];
        }
        $last = $this->holdings->lastGrants([$holding])[$holding->id] ?? null;
        $until = $last === null ? null : $this->holdings->standingOf($holding, $holding->certification, $last, $this->holdings->today())->validUntil;

        return [new NotificationTarget(Recipient::person($person), [
            ...$this->values->of($person, $hook),
            self::CERTIFICATION => $holding->certification->name,
            self::VALID_UNTIL => $until === null ? 'It does not expire.' : "It is valid until {$until}.",
        ])];
    }
}
