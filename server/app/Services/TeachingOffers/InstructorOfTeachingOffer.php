<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Enums\TeachingOffers\TeachingOfferEnd;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Notifications\NoticeValues;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRules;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who is told that their offer to teach was accepted or declined (docs/design.md EVT-18, NTF-1): the
 * instructor of the offer the hook `teachingOffer.accepted` or `teachingOffer.declined` names, by the
 * channels they chose, with the program's name and, for an acceptance, the class and its first start, or,
 * for a refusal, the admin's reason. Nobody is told where the offer no longer ended as the hook says.
 */
final readonly class InstructorOfTeachingOffer implements NotificationReceivers
{
    /** The parameter that names the program. */
    public const string PROGRAM = 'program';

    /** The parameter that names the class. */
    public const string CLASS_TITLE = 'class';

    /** The parameter that gives when the session starts. */
    public const string START = 'start';

    /** The parameter that gives the admin's reason. */
    public const string REASON = 'reason';

    /** How a start is written in the notice. */
    private const string START_WORDS = 'l j F \a\t g:i a';

    /**
     * @param  TeachingOfferReader  $reader  The offer.
     * @param  TeacherNeeds  $needs  The class's first start.
     * @param  SessionRules  $rules  The session's title.
     * @param  SessionDays  $days  The organization's time of a moment.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     */
    public function __construct(
        private TeachingOfferReader $reader,
        private TeacherNeeds $needs,
        private SessionRules $rules,
        private SessionDays $days,
        private NoticeValues $values,
    ) {}

    /**
     * The offer's instructor, where it still ended as the hook says.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no offer.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $offerId = $hook->ids['teachingOfferId'] ?? throw new \LogicException("The hook {$hook->name->value} names no offer, so the notification {$entry->key} has nobody to tell.");
        $offer = $this->reader->find((string) $offerId);
        $end = $hook->name === HookName::TeachingOfferAccepted ? TeachingOfferEnd::Accepted : TeachingOfferEnd::Declined;
        if ($offer === null || $offer->ended_as !== $end) {
            return [];
        }
        $person = Person::query()->whereKey($offer->person_id)->first();
        $program = Program::query()->whereKey($offer->program_id)->first();
        if ($person === null || $program === null) {
            return [];
        }
        $values = [self::PROGRAM => $program->name];
        if ($end === TeachingOfferEnd::Accepted) {
            $session = $offer->session_id === null ? null : Session::query()->whereKey($offer->session_id)->first();
            if ($session === null) {
                return [];
            }
            $first = $this->needs->firstStart($session);
            $values[self::CLASS_TITLE] = $this->rules->one($session)->title;
            $values[self::START] = $this->days->local($first)->format(self::START_WORDS);
        } else {
            $values[self::REASON] = (string) $offer->end_reason;
        }

        return [new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values])];
    }
}
