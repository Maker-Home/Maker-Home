<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Enums\Recovery\RecoveryNextStepType;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryHold;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\Sequences;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Recovery\RecoveryCaseView;
use App\Support\Recovery\RecoveryFollowUp;
use App\Support\Recovery\RecoveryNextStep;

/**
 * How admins follow each of some cases through (docs/design.md PAY-26, PAY-35, R172), read for them all at
 * once in a fixed number of statements and never stored (P6): when a link of the case was last opened,
 * when the newest message about it was made, when a personal contact was last logged, who holds it, and
 * what comes next.
 *
 * What comes next for an open case is the day the payer promised to pay by, where a hold with a day is in
 * force. Otherwise it is the soonest of the schedule's next retry and the next message of its sequences,
 * neither of which comes while it is held, and the day for a personal contact, which stays until a
 * contact is logged; on one day a retry comes before a message and a message before a contact.
 */
final readonly class RecoveryFollowUps
{
    /** The sequences about a case or a hold of it, each of which sends the case's messages. */
    private const array CASE_SEQUENCES = [RecoveryNotices::DUES, RecoveryNotices::ITEM, RecoveryNotices::DONATION, RecoveryNotices::LEGACY_SUBSCRIPTION, RecoveryNotices::INVOICE_NOT_PAID];

    /**
     * @param  RecoveryReader  $reader  The day a case comes to the admins.
     * @param  RecoveryCaseNotes  $notes  The last contact logged.
     * @param  RecoveryCaseMessages  $messages  The newest message.
     * @param  SinglePurposeLinkService  $links  When a case's link was last opened.
     * @param  Sequences  $sequences  When the next step of a case's sequences is due.
     * @param  MembershipDays  $days  The day of a moment, in the organization's time zone.
     * @param  IntegrationKeyService  $keys  The integration key that holds a case.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryCaseNotes $notes,
        private RecoveryCaseMessages $messages,
        private SinglePurposeLinkService $links,
        private Sequences $sequences,
        private MembershipDays $days,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * How each of some cases is followed through.
     *
     * @param  list<RecoveryCaseView>  $views  The cases as they stand.
     * @return array<int, RecoveryFollowUp> By each case's row key.
     */
    public function of(array $views): array
    {
        if ($views === []) {
            return [];
        }
        $caseKeys = array_map(static fn (RecoveryCaseView $view): int => $view->case->id, $views);
        $caseIds = array_map(static fn (RecoveryCaseView $view): string => $view->case->public_id, $views);
        $opened = $this->links->lastExchangedAtOf(SinglePurposeLinkType::PayOverdue, $caseIds);
        $messaged = $this->messages->lastOf($caseIds);
        $contacted = $this->notes->lastContactsOf($caseKeys);
        $subjects = [];
        foreach (RecoveryHold::query()->whereIn('recovery_case_id', $caseKeys)->get(['public_id', 'recovery_case_id']) as $hold) {
            $subjects[$hold->public_id] = $hold->recovery_case_id;
        }
        foreach ($views as $view) {
            $subjects[$view->case->public_id] = $view->case->id;
        }
        $nextMessage = [];
        foreach ($this->sequences->nextDueOf(self::CASE_SEQUENCES, array_map(strval(...), array_keys($subjects))) as $subjectId => $due) {
            $caseKey = $subjects[$subjectId];
            $day = $this->days->dayOf($due);
            if (! isset($nextMessage[$caseKey]) || $day < $nextMessage[$caseKey]) {
                $nextMessage[$caseKey] = $day;
            }
        }
        $holders = array_values(array_unique(array_filter(array_map(static fn (RecoveryCaseView $view): ?int => $view->hold?->held_by_person_id, $views), static fn (?int $key): bool => $key !== null)));
        $admins = $holders === [] ? [] : Person::query()->whereIn('id', $holders)->get()->keyBy('id')->all();
        $keys = $this->keys->referencesOf(array_map(static fn (RecoveryCaseView $view): ?int => $view->hold?->held_by_integration_key_id, $views));

        $followUps = [];
        foreach ($views as $view) {
            $case = $view->case;
            $lastContact = $contacted[$case->id] ?? null;
            $admin = $view->hold === null || $view->hold->held_by_person_id === null ? null : ($admins[$view->hold->held_by_person_id] ?? null);
            $keyId = $view->hold === null || $view->hold->held_by_integration_key_id === null ? null : ($keys[$view->hold->held_by_integration_key_id] ?? null);
            $followUps[$case->id] = new RecoveryFollowUp(
                $this->nextStep($view, $nextMessage[$case->id] ?? null, $lastContact),
                $opened[$case->public_id] ?? null,
                $messaged[$case->public_id] ?? null,
                $lastContact,
                $admin instanceof Person ? $admin : null,
                $keyId,
            );
        }

        return $followUps;
    }

    /**
     * What comes next for a case.
     *
     * @param  RecoveryCaseView  $view  The case as it stands.
     * @param  ?string  $nextMessageOn  The day the next step of its sequences is due; null for none.
     * @param  ?\DateTimeInterface  $lastContact  When a contact was last logged on it; null for never.
     */
    private function nextStep(RecoveryCaseView $view, ?string $nextMessageOn, ?\DateTimeInterface $lastContact): ?RecoveryNextStep
    {
        if (! $view->standing->isOpen()) {
            return null;
        }
        $hold = $view->hold;
        if ($hold !== null && $hold->expected_payment_on !== null) {
            return new RecoveryNextStep(RecoveryNextStepType::ExpectedPayment, $hold->expected_payment_on);
        }
        $candidates = [];
        if ($hold === null && $view->nextRetryOn !== null) {
            $candidates[] = new RecoveryNextStep(RecoveryNextStepType::Retry, $view->nextRetryOn);
        }
        if ($hold === null && $nextMessageOn !== null) {
            $candidates[] = new RecoveryNextStep(RecoveryNextStepType::Message, $nextMessageOn);
        }
        if ($this->notes->contactOwed($view->case, $lastContact)) {
            $candidates[] = new RecoveryNextStep(RecoveryNextStepType::Contact, $this->reader->needsContactOn($view->case));
        }
        $soonest = null;
        foreach ($candidates as $candidate) {
            if ($soonest === null || $candidate->on < $soonest->on) {
                $soonest = $candidate;
            }
        }

        return $soonest;
    }
}
