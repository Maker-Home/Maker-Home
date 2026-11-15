<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CurrentToken;
use App\ApiClient\EventPriceFor;
use App\ApiClient\InvoiceLineKind;
use App\ApiClient\Money;
use App\ApiClient\PaymentMethodKind;
use App\ApiClient\PaymentsSavedMethod;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\PersonSummary;
use App\ApiClient\QuotePriceRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RegistrationState;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Reads what the member's side of an event's panel draws for the person signed in ({@see MemberSide}),
 * from the event as readEvent answered it and from what the server answers beside it. Every fact is the
 * server's:
 *
 * - **What the event is to them:** `yours`: registered, and how it stands; free to register; or what is
 *   missing, in the words registering would refuse with.
 * - **The amount on the button:** quotePrice, for the seat and for the materials fee where each is more
 *   than nothing, the two totals added, since one invoice holds both lines.
 * - **The saved card:** listPersonPaymentMethods, the one their payments are charged to.
 * - **The waiver:** where the server says it is missing, the agreement it names, found among the
 *   person's own agreements (listPersonAgreements) by its name in the server's words, with the number of
 *   the version they sign now. A tick is drawn only where it is found; otherwise the server's words stand
 *   in place of the button.
 * - **Who is coming:** for a guardian, themselves and the children their record names.
 *
 * Nothing is read that the side does not draw: a person registered is asked for no card, and an event
 * with nothing to pay for no quote.
 */
final readonly class MemberSides
{
    /** What the side says where the server says the person may not register and gives no words. */
    public const string CANNOT = 'You cannot register for this event now.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in: their id, record and agreements.
     * @param  RefusalsForPeople  $refusals  A refusal as the side shows it.
     * @param  IdempotencyKeys  $keys  The key of the side's form.
     * @param  UrlGenerator  $urls  The waiver's page.
     * @param  ClockInterface  $clock  Now, for what canceling now gives back.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private ClockInterface $clock,
    ) {}

    /**
     * The side for the person signed in.
     *
     * @param  Request  $request  The page's request, with what the last press left.
     * @param  CalendarEvent  $event  The event, as readEvent answered it to them.
     * @param  EventPanel  $panel  The panel's words, whose facts say when and where.
     * @param  FormFaults  $faults  What the last press left: its refusal, or what it did.
     */
    public function of(Request $request, CalendarEvent $event, EventPanel $panel, FormFaults $faults): MemberSide
    {
        $refusal = $faults->refusalFor(MemberSide::REGISTER_FORM) ?? $faults->refusalFor(MemberSide::CANCEL_FORM);
        $closing = TermsWords::closingLine($event->terms, self::firstStart($event));
        $paid = self::paid($event);
        $yours = $event->yours;
        if ($yours === null) {
            return self::side(MemberSide::UNKNOWN, '', $closing, $refusal, $faults->done);
        }
        if ($yours->registrationId !== null) {
            $paying = $yours->registrationState === RegistrationState::AwaitingPayment;
            $now = \DateTimeImmutable::createFromInterface($this->clock->now());

            return self::side(
                $paying ? MemberSide::PAYING : MemberSide::REGISTERED,
                $this->keys->forForm($request, MemberSide::CANCEL_FORM), $closing, $refusal, $faults->done,
                givenBack: $paying ? null : TermsWords::givenBack($event->terms, $now, $paid),
                registeredLine: self::whenAndWhere($panel),
                registrationId: $yours->registrationId,
            );
        }
        $key = $this->keys->forForm($request, MemberSide::REGISTER_FORM);
        $waiverWords = match (true) {
            $yours->missing?->code === RefusalCode::AgreementNeeded->value => $yours->missing->words,
            $refusal?->code === RefusalCode::AgreementNeeded->value => $refusal->message,
            default => null,
        };
        $waiver = $event->waiverAsked && $waiverWords !== null ? $this->waiver($event->id, $waiverWords) : null;
        if (! $yours->mayRegister && ($yours->missing?->code !== RefusalCode::AgreementNeeded->value || $waiver === null)) {
            return self::side(MemberSide::MISSING, $key, $closing, $refusal, $faults->done, $yours->missing->words ?? self::CANNOT);
        }
        $method = null;
        $button = 'Register';
        if ($paid) {
            $saved = $this->savedMethod();
            if ($saved instanceof ShownRefusal) {
                return self::side(MemberSide::MISSING, $key, $closing, $refusal, $faults->done, $saved->message);
            }
            if ($saved === null) {
                return self::side(MemberSide::NO_METHOD, $key, $closing, $refusal, $faults->done);
            }
            $amount = $this->quoted($event);
            if ($amount instanceof ShownRefusal) {
                return self::side(MemberSide::MISSING, $key, $closing, $refusal, $faults->done, $amount->message);
            }
            $method = self::methodWords($saved);
            $button = 'Register and pay '.$amount;
        }

        return self::side(MemberSide::REGISTER, $key, $closing, $refusal, $faults->done, method: $method, waiver: $waiver, button: $button, who: $this->who());
    }

    /**
     * The side in one state, with the closing line and what the last press left.
     *
     * @param  string  $state  One of MemberSide's states.
     * @param  string  $key  The idempotency key of the side's form; empty where it has none.
     * @param  string  $closing  The closing line.
     * @param  ?ShownRefusal  $refusal  The refusal of the last press.
     * @param  ?string  $done  What the last press did.
     * @param  ?string  $missing  What keeps the person from registering, in the server's words.
     * @param  ?string  $method  The saved card's row.
     * @param  ?array{key: string, version: int, href: string}  $waiver  The waiver to tick.
     * @param  ?string  $button  What the button says.
     * @param  list<array{id: string, name: string, own: bool}>  $who  Who may come.
     * @param  ?string  $givenBack  What canceling now gives back.
     * @param  ?string  $registeredLine  When and where, for a person registered.
     * @param  ?string  $registrationId  The person's registration.
     */
    private static function side(string $state, string $key, string $closing, ?ShownRefusal $refusal, ?string $done, ?string $missing = null, ?string $method = null, ?array $waiver = null, ?string $button = null, array $who = [], ?string $givenBack = null, ?string $registeredLine = null, ?string $registrationId = null): MemberSide
    {
        return new MemberSide($state, $missing, $registrationId, $method, $waiver, $button, $who, $closing, $givenBack, $registeredLine, $refusal, $done, $key);
    }

    /**
     * Whether registering has anything to pay: the price the server says the person pays, or the
     * materials fee, is more than nothing.
     *
     * @param  CalendarEvent  $event  The event.
     */
    public static function paid(CalendarEvent $event): bool
    {
        $price = $event->priceFor === EventPriceFor::Member ? $event->prices->member : $event->prices->nonmember;

        return ($price !== null && $price->amount > 0) || ($event->prices->materialsFee !== null && $event->prices->materialsFee->amount > 0);
    }

    /**
     * When its first meeting starts; null where it has none.
     *
     * @param  CalendarEvent  $event  The event.
     */
    private static function firstStart(CalendarEvent $event): ?\DateTimeImmutable
    {
        $starts = array_map(static fn (CalendarMeeting $meeting): \DateTimeImmutable => $meeting->startsAt, $event->meetings);

        return $starts === [] ? null : min($starts);
    }

    /**
     * When and where, for a person registered, from the panel's own facts: "Wed 18 November · 6:30 pm to
     * 9:00 pm · Room one".
     *
     * @param  EventPanel  $panel  The panel's words.
     */
    private static function whenAndWhere(EventPanel $panel): ?string
    {
        $parts = [];
        foreach ($panel->facts as $fact) {
            if (in_array($fact['label'], ['When', 'Where'], true)) {
                array_push($parts, ...(is_array($fact['value']) ? $fact['value'] : [$fact['value']]));
            }
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * The person's saved method, the one their payments are charged to.
     *
     * @return PaymentsSavedMethod|ShownRefusal|null Null where they have none; the server's refusal where
     *                                               it could not be read.
     */
    private function savedMethod(): PaymentsSavedMethod|ShownRefusal|null
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return new ShownRefusal(RefusalCode::Unexpected->value, MemberSide::UNKNOWN_WORDS);
        }
        $methods = $this->api->listPersonPaymentMethods($token->personId);
        if ($methods instanceof Refusal) {
            return $this->refusals->forPerson($methods, 'listPersonPaymentMethods');
        }

        return $methods->items[0] ?? null;
    }

    /**
     * A saved method as its row says it: "Visa ending 4242", "Card ending 4242", "Bank account ending 6789".
     *
     * @param  PaymentsSavedMethod  $method  The method.
     */
    public static function methodWords(PaymentsSavedMethod $method): string
    {
        $what = $method->brand !== null && trim($method->brand) !== '' ? ucfirst(trim($method->brand)) : match ($method->kind) {
            PaymentMethodKind::BankAccount => 'Bank account',
            PaymentMethodKind::PaymentAccount => 'Saved account',
            default => 'Card',
        };

        return $method->lastFour === null ? $what : $what.' ending '.$method->lastFour;
    }

    /**
     * What registering costs the person, as the server quotes it: the seat and the materials fee, each
     * where it is more than nothing, the totals added.
     *
     * @param  CalendarEvent  $event  The event.
     * @return string|ShownRefusal The amount in words ("$160"); the server's refusal where it would not quote.
     */
    private function quoted(CalendarEvent $event): string|ShownRefusal
    {
        $price = $event->priceFor === EventPriceFor::Member ? $event->prices->member : $event->prices->nonmember;
        $asks = [];
        if ($price !== null && $price->amount > 0) {
            $asks[] = InvoiceLineKind::ClassSeat;
        }
        if ($event->prices->materialsFee !== null && $event->prices->materialsFee->amount > 0) {
            $asks[] = InvoiceLineKind::MaterialsFee;
        }
        $total = null;
        foreach ($asks as $kind) {
            $quote = $this->api->quotePrice(new QuotePriceRequest($kind, $event->id));
            if ($quote instanceof Refusal) {
                return $this->refusals->forPerson($quote, 'quotePrice');
            }
            if ($total !== null && $total->currency !== $quote->total->currency) {
                return new ShownRefusal(RefusalCode::Unexpected->value, MemberSide::UNKNOWN_WORDS);
            }
            $total = new Money(($total->amount ?? 0) + $quote->total->amount, $quote->total->currency);
        }

        return $total === null ? 'Free' : MoneyAmount::spoken($total->amount, $total->currency);
    }

    /**
     * The waiver the server names in its words, among the person's own agreements, with the version they
     * sign now and the page of its text. Where two names are in the words, the longer is the one named.
     *
     * @param  string  $eventId  The event, which the waiver's page leads back to.
     * @param  string  $words  The server's words that name it.
     * @return ?array{key: string, version: int, href: string} Null where it is not found.
     */
    private function waiver(string $eventId, string $words): ?array
    {
        $agreements = $this->person->agreements();
        if (! $agreements instanceof PersonAgreementList) {
            return null;
        }
        $named = array_values(array_filter($agreements->items, static fn (PersonAgreement $agreement): bool => trim($agreement->name) !== '' && mb_stripos($words, $agreement->name) !== false));
        usort($named, static fn (PersonAgreement $one, PersonAgreement $other): int => mb_strlen($other->name) <=> mb_strlen($one->name));
        $found = $named[0] ?? null;

        return $found === null ? null : [
            'key' => $found->agreementKey,
            'version' => $found->currentVersionNumber,
            'href' => $this->urls->route('events.waiver', ['eventId' => $eventId, 'agreementKey' => $found->agreementKey, 'versionNumber' => $found->currentVersionNumber], false),
        ];
    }

    /**
     * Who may come, for a guardian: themselves first, then each child their record names. Empty for a
     * person with no children, who registers themselves alone.
     *
     * @return list<array{id: string, name: string, own: bool}>
     */
    private function who(): array
    {
        $record = $this->person->record();
        if (! $record instanceof Person || ($record->guardianOf ?? []) === []) {
            return [];
        }

        return [
            ['id' => $record->id, 'name' => $record->name, 'own' => true],
            ...array_map(static fn (PersonSummary $child): array => ['id' => $child->id, 'name' => $child->name, 'own' => false], $record->guardianOf ?? []),
        ];
    }
}
