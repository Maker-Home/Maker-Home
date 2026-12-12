<?php

declare(strict_types=1);

namespace App\Listeners\Registrations;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Services\Registrations\CheckIns;
use App\Support\Hooks\HookAnnouncement;

/**
 * Checks a person in at each class they arrived at waiting to sign, the moment nothing it asks is left for
 * them (docs/design.md AGR-6, EVT-9): the registrations part's listener on the agreements part's
 * `agreement.signed`. A signature of another agreement, or one that does not make them current, checks in
 * nothing; a row checked in already is left, so a hook delivered twice checks each in once.
 */
final readonly class CheckInOnceSigned implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::AgreementSigned;

    /**
     * @param  PersonRepository  $people  Finds the person who signed.
     * @param  CheckIns  $checkIns  Checks in each row that waited.
     */
    public function __construct(
        private PersonRepository $people,
        private CheckIns $checkIns,
    ) {}

    /**
     * Check in what waited for this person's signature.
     *
     * @param  HookAnnouncement  $hook  The signature's hook.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person !== null) {
            $this->checkIns->followSignature($person);
        }
    }
}
