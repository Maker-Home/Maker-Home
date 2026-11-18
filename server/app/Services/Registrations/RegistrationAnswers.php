<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonPhotoFiles;
use App\Enums\EventGround\RegistrationState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\Registrations\Registrant;
use App\Http\Resources\Registrations\Registration as RegistrationAnswer;
use App\Http\Resources\Registrations\RegistrationCancellation;
use App\Http\Resources\Registrations\RegistrationsMade as RegistrationsMadeAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Agreements\AgreementVersion;
use App\Models\Events\Event;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\EventGround\EventTermsReader;
use App\Services\Events\EventBook;
use App\Services\Events\EventRules;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentsReader;
use App\Support\Events\EventRuleSet;
use App\Support\Memberships\Money as MoneyValue;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Registrations\RegistrationsMade;

/**
 * The answers of the registrations part (docs/design.md EVT-3, EVT-7, EVT-33, POR-8, ADM-1): a registration with
 * its event and people, when its class pass was last issued, and whether it may be canceled now, by the rule the cancel keeps, what a call to register made with its charge, a cancel with what it gives back, and
 * who is registered for an event with their waiver.
 */
final readonly class RegistrationAnswers
{
    /**
     * @param  RegistrationChecks  $checks  Who is current in an event's waiver.
     * @param  PaymentsReader  $payments  The charge a call ordered.
     * @param  EventRules  $rules  Each event's title, a class's its course's name.
     * @param  EventBook  $events  Each event's meetings.
     * @param  EventTermsReader  $terms  Each event's terms, which say until when a person cancels.
     * @param  MembershipDays  $days  Now.
     * @param  ClassPasses  $passes  When each registration's working class pass was issued.
     * @param  PersonPhotoFiles  $photos  Which people registered have a photo the roster shows.
     */
    public function __construct(
        private RegistrationChecks $checks,
        private PaymentsReader $payments,
        private EventRules $rules,
        private EventBook $events,
        private EventTermsReader $terms,
        private MembershipDays $days,
        private ClassPasses $passes,
        private PersonPhotoFiles $photos,
    ) {}

    /**
     * The answers for registrations, in the order given.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  bool  $byLink  Whether the caller holds the token of the link that manages one: it is given
     *                        who registered it as none, and who is registered as none while the address
     *                        its confirmation went to is not proven.
     * @return list<RegistrationAnswer>
     */
    public function registrations(array $registrations, bool $byLink = false): array
    {
        if ($registrations === []) {
            return [];
        }
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->keyBy('id');
        $people = $this->people($registrations);
        $titles = array_map(static fn (EventRuleSet $set): string => $set->title, $this->rules->of(array_values($events->all())));
        $meetings = $this->events->meetingsOf(array_values($events->all()));
        $terms = [];
        foreach ($events as $key => $event) {
            $terms[$key] = $this->terms->termsOf($event, $meetings[$key] ?? []);
        }
        $now = $this->days->now();
        $invoiceKeys = array_values(array_filter(array_map(static fn (Registration $registration): ?int => $registration->invoice_id, $registrations)));
        $invoices = $invoiceKeys === [] ? [] : Invoice::query()->whereKey($invoiceKeys)->pluck('public_id', 'id')->all();
        $passes = $this->passes->issuedAtOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));

        return array_map(static function (Registration $registration) use ($events, $people, $invoices, $titles, $byLink, $terms, $now, $passes): RegistrationAnswer {
            $event = $events->get($registration->event_id);
            $person = $people[$registration->person_id] ?? null;
            if (! $event instanceof Event || $person === null) {
                throw new \LogicException('A registration names an event and a person on file.');
            }
            $registrar = $byLink ? null : ($people[$registration->registered_by_person_id] ?? null);
            $invoiceId = $registration->invoice_id === null ? null : PublicId::fromText((string) ($invoices[$registration->invoice_id] ?? ''));
            $invoiceId = $invoiceId instanceof PublicId ? $invoiceId : null;

            return new RegistrationAnswer(
                $registration->publicId(),
                $event->publicId(),
                $titles[$event->id],
                $byLink && $registration->address_confirmed_at === null ? null : PersonSummary::of($person),
                $registrar === null ? null : PersonSummary::of($registrar),
                $registration->state(),
                $registration->price_for,
                Money::of($registration->price()),
                $invoiceId,
                $registration->without_charge,
                $registration->reason,
                $registration->created_at,
                $registration->confirmed_at,
                $registration->canceled_at,
                $registration->cancel_reason,
                $registration->canceled_at === null && $terms[$event->id]->personMayCancelAt($now),
                $terms[$event->id]->startsAt,
                $registration->guest_count,
                $passes[$registration->id] ?? null,
                $person->publicId(),
            );
        }, $registrations);
    }

    /**
     * The answer for what a call to register made.
     *
     * @param  RegistrationsMade  $made  What it made.
     */
    public function made(RegistrationsMade $made): RegistrationsMadeAnswer
    {
        return new RegistrationsMadeAnswer(
            $this->registrations($made->registrations),
            $made->charge === null ? null : PaymentsCharge::of($this->payments->chargeView($made->charge)),
        );
    }

    /**
     * The answer for a cancel.
     *
     * @param  RegistrationCanceled  $canceled  The cancel.
     * @param  bool  $byLink  Whether the caller holds the token of the link that manages it, as {@see registrations()} takes it.
     */
    public function canceled(RegistrationCanceled $canceled, bool $byLink = false): RegistrationCancellation
    {
        $refund = $canceled->refund;

        return new RegistrationCancellation(
            $this->registrations([$canceled->registration], $byLink)[0],
            $refund === null ? null : Money::of(new MoneyValue($refund->amount, $refund->currency)),
            $refund?->publicId(),
        );
    }

    /**
     * Who is registered for an event, in the order given, each with whether they are current in its waiver,
     * and whether the roster's photo of them is given: only for a registration confirmed, of a person with
     * an orientation photo or one they gave.
     *
     * @param  Event  $event  The event.
     * @param  list<Registration>  $registrations  Its registrations.
     * @return list<Registrant>
     */
    public function registrants(Event $event, array $registrations): array
    {
        $people = $this->people($registrations);
        $version = $this->checks->waiverVersion($event);
        $notCurrent = $version instanceof AgreementVersion ? array_map(static fn (Person $person): int => $person->id, $this->checks->notCurrent($version, array_values($people))) : [];
        $asked = $version instanceof AgreementVersion || $version instanceof Refusal;
        $confirmed = array_values(array_filter($registrations, static fn (Registration $registration): bool => $registration->state() === RegistrationState::Confirmed));
        $withPhoto = $this->photos->rosterHolders(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $confirmed))));

        return array_map(static function (Registration $registration) use ($people, $notCurrent, $asked, $version, $withPhoto): Registrant {
            $person = $people[$registration->person_id] ?? throw new \LogicException('A registration names a person on file.');

            return new Registrant(
                $registration->publicId(),
                PersonSummary::of($person),
                $registration->state(),
                $asked ? ($version instanceof AgreementVersion && ! in_array($person->id, $notCurrent, true)) : null,
                $registration->created_at,
                $registration->guest_count,
                $registration->state() === RegistrationState::Confirmed && isset($withPhoto[$registration->person_id]),
            );
        }, $registrations);
    }

    /**
     * The people the registrations name, by row key.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, Person>
     */
    private function people(array $registrations): array
    {
        $keys = [];
        foreach ($registrations as $registration) {
            $keys[] = $registration->person_id;
            $keys[] = $registration->registered_by_person_id;
        }

        return Person::query()->whereKey(array_values(array_unique($keys)))->get()->keyBy('id')->all();
    }
}
