<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Registrations\WalkInCodeStatus;
use App\Enums\Sessions\SessionPriceFor;
use App\Http\Resources\Calendar\SessionMissing;
use App\Http\Resources\Calendar\SessionOther;
use App\Http\Resources\Calendar\SessionToSign;
use App\Http\Resources\Memberships\Money as MoneyResource;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\WalkInCode as WalkInCodeResource;
use App\Http\Resources\Registrations\WalkInCodeRegistration;
use App\Http\Resources\Registrations\WalkInCodeYours;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\WalkInCode;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionResources;
use App\Support\Api\Caller;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\SeatCharge;
use App\Support\Sessions\RegistrationOther;

/**
 * The answers of walk-in codes (docs/design.md EVT-40): each with its session's id and where it stands,
 * and, for a list of a session's codes, who made it and the registrations made with it, for a page in a
 * fixed number of statements; and, to a caller who reads one, the session it lets them into and what their
 * own seat costs them while it is theirs to use, and to a signed-in caller what it is to them.
 */
final readonly class WalkInCodeResources
{
    /** How long the words of a line's session title are, as both ways of registering cut them. */
    private const int TITLE_LENGTH = 150;

    /**
     * @param  WalkInCodes  $codes  Where each stands, and whether one would let a person in.
     * @param  RegistrationChecks  $checks  The checks of registering, with what a code lifts, and what is still to sign.
     * @param  SessionPurchases  $purchases  Whether a payment for seats the caller bought at the session is going through.
     * @param  RosterAuthorization  $authorization  Whose registrations the caller is given, as the roster gives them.
     * @param  SessionResources  $sessionResources  The session, as reading it by its id answers it.
     * @param  ProgramAudiences  $audiences  Which price the caller would pay, and whether they are a member.
     * @param  SessionRepository  $repository  The session's prices as they stand.
     * @param  PriceQuotes  $quotes  The price quote both ways of registering are billed by.
     * @param  MembershipDays  $days  Today, the day a quote is asked for.
     * @param  LedgerReader  $ledger  The currency the organization charges in, for a seat that costs nothing, and the reader's credit to spend.
     * @param  RegistrationDetailsReader  $details  The other people a reader may register with the code.
     * @param  BatchVisibility  $visible  What the reader sees of those people's names, read for them all at once.
     */
    public function __construct(
        private WalkInCodes $codes,
        private RegistrationChecks $checks,
        private SessionPurchases $purchases,
        private RosterAuthorization $authorization,
        private SessionResources $sessionResources,
        private ProgramAudiences $audiences,
        private SessionRepository $repository,
        private PriceQuotes $quotes,
        private MembershipDays $days,
        private LedgerReader $ledger,
        private RegistrationDetailsReader $details,
        private BatchVisibility $visible,
    ) {}

    /**
     * The answer of a code by itself, as the press that made it gives it, with its secret.
     *
     * @param  WalkInCode  $code  The code.
     * @param  string  $secret  Its secret, given by the press that made it alone.
     */
    public function one(WalkInCode $code, #[\SensitiveParameter] string $secret): WalkInCodeResource
    {
        $standing = $this->codes->statusesOf([$code])[$code->id];

        return new WalkInCodeResource($code->publicId(), self::sessionIdOf($code), $code->created_at, $code->expires_at, $standing->status, $secret);
    }

    /**
     * The answer of a code to a caller who read it with its secret: with the session it lets them into,
     * answered whole as reading it by its id answers it, a session for members included, and what its one
     * seat costs them, while the code is `open`, or `paying` or `used` by their own purchase or registration.
     * A draft or a private session is left out, as reading it answers it not found, and so is the session of a
     * code that has ended or is another person's.
     *
     * @param  WalkInCode  $code  The code, its secret proven.
     * @param  Caller  $caller  Who reads it.
     * @param  ?Person  $reader  The person signed in, who is told what it is to them; null for none.
     * @param  ?string  $levelId  The pricing level the price is for; null, or one the session does not offer, for its first offered (EVT-43).
     */
    public function read(WalkInCode $code, Caller $caller, ?Person $reader, ?string $levelId = null): WalkInCodeResource
    {
        $standing = $this->codes->statusesOf([$code])[$code->id];
        $session = Session::query()->whereKey($code->session_id)->firstOrFail();
        $theirs = $standing->status === WalkInCodeStatus::Open || ($reader !== null && $standing->isOwnedBy($reader->id));
        $shown = $theirs && $session->published_at !== null && ! $session->private;
        $answer = $shown ? $this->sessionResources->calendar([$session], $this->audiences->viewerOf($caller), $reader, byId: true, asking: $caller, audienceLifted: true)[0] : null;
        $price = $shown ? $this->charged($session, $reader, $levelId) : null;
        // The reader's credit comes off it, as registering with the code works it out (PAY-32).
        $credit = $price === null ? null : new MoneyResource($reader === null ? 0 : $this->ledger->creditApplied($reader, $price->amount), $price->currency);

        return new WalkInCodeResource(
            $code->publicId(),
            $session->publicId(),
            $code->created_at,
            $code->expires_at,
            $standing->status,
            yours: $reader === null ? null : $this->yours($code, $reader, $caller),
            session: $answer,
            price: $price,
            creditApplied: $credit,
            amountDue: $price === null || $credit === null ? null : MoneyResource::of(new Money($price->amount, $price->currency)->minus(new Money($credit->amount, $credit->currency))),
        );
    }

    /**
     * What one seat with a code is charged to a reader, tax included: the price quote's total for the seat
     * and the materials fee, the lines both ways of registering bill ({@see SeatCharge::items()}), for the
     * reader as the payer, or for nobody named where nobody is signed in. An amount of 0 where there is
     * nothing to pay, and null where the quote is refused, so no amount is shown that would not be charged
     * and a price that cannot be said is not taken for nothing.
     *
     * @param  Session  $session  The session.
     * @param  ?Person  $reader  The person signed in; null for none.
     * @param  ?string  $levelId  The pricing level of the seat; null, or one the session does not offer, for its first offered.
     */
    private function charged(Session $session, ?Person $reader, ?string $levelId): ?MoneyResource
    {
        $rules = $this->repository->rulesOf($session);
        $level = $levelId === null ? null : $rules->level($levelId);
        $level = $level === null || $level->retired ? $rules->first() : $level;
        $charge = RegistrationChecks::seatCharge($rules, $level, $reader === null ? SessionPriceFor::Nonmember : $this->checks->priceFor($reader));
        $beforeTax = $charge->total();
        if ($beforeTax === null) {
            return new MoneyResource(0, $this->ledger->currency());
        }
        $currency = $beforeTax->currency;
        $lines = $this->quotes->quote(new PriceRequest($charge->items($session->public_id, mb_substr($rules->title, 0, self::TITLE_LENGTH), new Money(0, $currency), $reader?->public_id), $this->days->today(), $reader?->public_id));
        if ($lines instanceof Refusal) {
            return null;
        }
        $total = array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $lines));

        return new MoneyResource(max(0, $total), $currency);
    }

    /**
     * What a code is to a person, as registering with it now would answer them, outside any lock: a
     * payment for seats of theirs at the session going through, then a code that no longer lets them in,
     * then the checks of registering with what it lifts; and the other people they may register with it.
     *
     * @param  WalkInCode  $code  The code.
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who reads it, for what of the others' names they see, read for them all at once.
     */
    private function yours(WalkInCode $code, Person $person, Caller $caller): WalkInCodeYours
    {
        $session = Session::query()->whereKey($code->session_id)->firstOrFail();
        $refusal = match (true) {
            $this->purchases->payingAt($person, [$session->id]) !== [] => SessionPurchases::paymentUnderWay(),
            ! $this->codes->worksFor($code, $person) => WalkInCodes::refused(),
            default => $this->checks->firstRefusal($session, [$person], $person, walkIn: true),
        };
        $toSign = $this->checks->toSign($session, $person);
        $others = $this->details->listOthers($person, $session, walkIn: true);
        $seen = $others === [] ? [] : $this->visible->listVisibleClasses($caller, array_map(static fn (RegistrationOther $other): Person => $other->person, $others));

        return new WalkInCodeYours(
            $refusal === null,
            $refusal === null ? null : new SessionMissing($refusal->code, $refusal->message),
            array_map(SessionToSign::of(...), $toSign),
            array_map(static fn (RegistrationOther $other): SessionOther => SessionOther::of($other, $seen[$other->person->public_id] ?? []), $others),
        );
    }

    /**
     * The answers of a list of a session's codes, in the order given. Each confirmed registration made with
     * a used code is named only where the roster gives the caller its person ({@see RosterAuthorization::shown()}),
     * in the order made; the code is `used` either way.
     *
     * @param  list<WalkInCode>  $codes  The codes, all of the session.
     * @param  Caller  $caller  Who lists them.
     * @param  Session  $session  The session whose codes they are.
     * @return list<WalkInCodeResource>
     */
    public function listed(array $codes, Caller $caller, Session $session): array
    {
        if ($codes === []) {
            return [];
        }
        $standings = $this->codes->statusesOf($codes);
        $used = [];
        foreach ($standings as $standing) {
            array_push($used, ...$standing->registrations);
        }
        $given = array_fill_keys(array_map(static fn (Registration $registration): int => $registration->id, $this->authorization->shown($caller, $session, $used)), true);
        $personKeys = array_map(static fn (WalkInCode $code): int => $code->made_by_person_id, $codes);
        foreach ($used as $registration) {
            if (isset($given[$registration->id])) {
                $personKeys[] = $registration->person_id;
            }
        }
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');
        $sessionId = $session->publicId();

        return array_map(static function (WalkInCode $code) use ($standings, $people, $sessionId, $given): WalkInCodeResource {
            $standing = $standings[$code->id];
            $maker = $people->get($code->made_by_person_id);
            $registrations = [];
            foreach ($standing->registrations as $registration) {
                $registered = isset($given[$registration->id]) ? $people->get($registration->person_id) : null;
                if ($registered instanceof Person) {
                    $registrations[] = new WalkInCodeRegistration($registration->publicId(), Reference::onRoster($registered, $registration));
                }
            }

            return new WalkInCodeResource(
                $code->publicId(),
                $sessionId,
                $code->created_at,
                $code->expires_at,
                $standing->status,
                null,
                $maker instanceof Person ? Reference::of($maker) : null,
                $registrations,
            );
        }, $codes);
    }

    /**
     * The public id of a code's session.
     *
     * @param  WalkInCode  $code  The code.
     */
    private static function sessionIdOf(WalkInCode $code): PublicId
    {
        return Session::query()->whereKey($code->session_id)->firstOrFail()->publicId();
    }
}
