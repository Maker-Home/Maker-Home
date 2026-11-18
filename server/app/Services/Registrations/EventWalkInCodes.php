<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Events\Teaching;
use App\Contracts\People\Suspensions;
use App\Contracts\RandomSource;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Registrations\EventWalkInCodeStatus;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Purchases\Purchases;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\EventWalkInCodeStanding;
use App\Support\Registrations\MadeEventWalkInCode;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Event walk-in codes (docs/design.md EVT-40): the one place a code is made, and where each code stands,
 * worked out each time and never stored ({@see statusesOf()}).
 *
 * An instructor's press makes a code for an event they teach, good for one seat until it runs out. Its
 * secret, 256 random bits, is shown once, in the answer of the press alone, and kept only as a fingerprint,
 * as a purchase's is: its id alone is no credential. A new press ends the instructor's earlier code for the
 * event that nobody used, by the rule of where a code stands, with nothing stored. The codes one person
 * makes are counted by the rate limit class `eventWalkInCode`, a code made and never a refused call
 * ({@see MadeLimit}).
 *
 * A person registers with a code by sending its id and its secret ({@see sent()}). Both ways of registering
 * ask whether it works for the event under the event's row lock, after the caller's own earlier purchase
 * with it is let go ({@see refusalAt()}), so of two people at once one has its seat and the other is
 * refused. The check before a purchase that holds one is paid asks whether it still lifts what it lifts
 * ({@see lifts()}).
 */
final readonly class EventWalkInCodes
{
    /** How many random bytes a code's secret has: 256 bits. */
    public const int SECRET_BYTES = 32;

    /**
     * @param  ConnectionInterface  $database  The transaction a code is made in.
     * @param  Teaching  $teaching  Whether its maker teaches the event, asked again under the event's lock.
     * @param  Suspensions  $suspensions  Whether its maker is suspended.
     * @param  Purchases  $purchases  Where a purchase that names a code stands.
     * @param  RandomSource  $random  The secret.
     * @param  SettingsReader  $settings  How long a code is good for.
     * @param  MadeLimit  $made  Counts each code made against the person's number an hour.
     * @param  RefusedCredentialLimit  $refused  Counts a wrong secret.
     * @param  EventDays  $days  The moment now.
     * @param  CursorPager  $pager  Pages a list.
     * @param  LoggerInterface  $log  The log.
     * @param  EventWalkInCodeColumns  $columns  Whether a purchase and a registration name their code yet.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Teaching $teaching,
        private Suspensions $suspensions,
        private Purchases $purchases,
        private RandomSource $random,
        private SettingsReader $settings,
        private MadeLimit $made,
        private RefusedCredentialLimit $refused,
        private EventDays $days,
        private CursorPager $pager,
        private LoggerInterface $log,
        private EventWalkInCodeColumns $columns,
    ) {}

    /**
     * The fingerprint a code's secret is kept as.
     *
     * @param  string  $secret  The secret.
     */
    public static function fingerprint(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', 'eventWalkInCodeSecret:'.$secret);
    }

    /**
     * A code by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?EventWalkInCode
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? EventWalkInCode::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * Make a code for an event, with the event locked: its maker is asked again to teach it, and it is to
     * take registrations here, be neither canceled nor private, and have its attendance not submitted.
     *
     * @param  Event  $event  The event, which the person teaches.
     * @param  Person  $by  The instructor who pressed.
     * @return MadeEventWalkInCode|Refusal A refusal: `notFound` for a person who no longer teaches it, as
     *                                     the permission step answers one; `eventCanceled`;
     *                                     `registrationNotHere` for an event that is private or not
     *                                     registered for here; `attendanceSubmitted`.
     */
    public function make(Event $event, Person $by): MadeEventWalkInCode|Refusal
    {
        return $this->database->transaction(function () use ($event, $by): MadeEventWalkInCode|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            // Asked again under the lock, so a person taken off the event meanwhile makes nothing.
            if (! $this->teaching->teachesEvent($by->id, $locked->id)) {
                return StandardRefusals::notFound();
            }
            $refusal = self::refusalOf($locked);
            if ($refusal !== null) {
                return $refusal;
            }
            $now = CarbonImmutable::instance($this->days->now());
            $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
            $code = new EventWalkInCode([
                'event_id' => $locked->id,
                'made_by_person_id' => $by->id,
                'secret_fingerprint' => self::fingerprint($secret),
                'expires_at' => $now->addSeconds(max(60, $this->settings->integer(RegistrationSettings::WALK_IN_CODE_SECONDS))),
            ]);
            $code->save();
            $this->made->countMade(RateLimitClass::EventWalkInCode, $by->publicId());
            $this->log->info('An event walk-in code was made', ['eventWalkInCodeId' => $code->public_id, 'eventId' => $locked->public_id]);

            return new MadeEventWalkInCode($code, $secret);
        });
    }

    /**
     * Whether a secret is a code's own: true, or the refusal `notFound`, exactly as for a code that does not
     * exist, once the wrong secret is counted against the caller's address; `overLimit` once the address is
     * past its number of refused credentials.
     *
     * @param  EventWalkInCode  $code  The code its path names.
     * @param  string  $secret  The secret sent.
     * @param  string  $callerAddress  The caller's address.
     */
    public function proven(EventWalkInCode $code, #[\SensitiveParameter] string $secret, string $callerAddress): true|Refusal
    {
        if (hash_equals($code->secret_fingerprint, self::fingerprint($secret))) {
            return true;
        }
        $over = $this->refused->refusedCredential($callerAddress);

        return $over === null ? StandardRefusals::notFound() : StandardRefusals::overLimit();
    }

    /**
     * The code a person sends to register with, once its secret is proven: the refusal `walkInCodeRefused`
     * for an id that names no code or a secret not its own, each counted against the caller's address as a
     * refused credential, and `overLimit` once the address is past its number of those.
     *
     * @param  string  $publicId  The code's id, as sent.
     * @param  string  $secret  Its secret, as sent.
     * @param  string  $callerAddress  The caller's address.
     */
    public function sent(string $publicId, #[\SensitiveParameter] string $secret, string $callerAddress): EventWalkInCode|Refusal
    {
        $code = $this->find($publicId);
        $fingerprint = self::fingerprint($secret);
        if ($code !== null && hash_equals($code->secret_fingerprint, $fingerprint)) {
            return $code;
        }

        return $this->refused->refusedCredential($callerAddress) === null ? self::refused() : StandardRefusals::overLimit();
    }

    /**
     * Why a code does not let a person into an event now; null where it does: it is the event's own and
     * `open`. Asked under the event's row lock, after the caller's own earlier purchase with it is let go.
     *
     * @param  EventWalkInCode  $code  The code, its secret proven.
     * @param  Event  $event  The event registered for, locked.
     */
    public function refusalAt(EventWalkInCode $code, Event $event): ?Refusal
    {
        if ($code->event_id !== $event->id || $this->statusesOf([$code])[$code->id]->status !== EventWalkInCodeStatus::Open) {
            return self::refused();
        }

        return null;
    }

    /**
     * Whether a code that a purchase holds still lifts what it lifts, as the check before the purchase is
     * paid asks it: its attendance is not submitted, and its maker still teaches the event and is not
     * suspended, by the same rule as where the code stands ({@see makersWhoLetIn()}). Whether the code has
     * run out is not asked: the purchase holds its seat for its own time.
     *
     * @param  EventWalkInCode  $code  The code.
     * @param  Event  $event  The event of the purchase.
     */
    public function lifts(EventWalkInCode $code, Event $event): bool
    {
        return $code->event_id === $event->id
            && $event->attendance_submitted_at === null
            && isset($this->makersWhoLetIn([$code], CarbonImmutable::instance($this->days->now()))[$code->event_id.':'.$code->made_by_person_id]);
    }

    /**
     * Whether a person is paying for a seat at an event with one of its codes now: a code of the event is
     * `paying`, by the rule of where a code stands. Attendance is not submitted while one is, so a charge
     * ordered before the submission settles into a seat the instructor can still check in. Asked under the
     * event's row lock, which both ways of registering with a code take too; false while the codes'
     * migration is pending, since no code exists then.
     *
     * @param  Event  $event  The event, locked.
     */
    public function payingAt(Event $event): bool
    {
        if (! $this->columns->areThere()) {
            return false;
        }
        $codes = array_values(EventWalkInCode::query()->where('event_id', $event->id)->orderBy('id')->get()->all());
        foreach ($this->statusesOf($codes) as $standing) {
            if ($standing->status === EventWalkInCodeStatus::Paying) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a code would let a person in if they pressed now, as their read of it asks: it is `open`, or
     * is `paying` only by their own open purchases, which registering lets go first.
     *
     * @param  EventWalkInCode  $code  The code.
     * @param  Person  $person  The person signed in.
     */
    public function worksFor(EventWalkInCode $code, Person $person): bool
    {
        return $this->statusesOf([$code], $person->id)[$code->id]->status === EventWalkInCodeStatus::Open;
    }

    /**
     * The code a purchase of seats was opened with; null for none, and for every purchase while the
     * column that names it is pending.
     *
     * @param  int  $purchaseKey  The purchase's row key.
     */
    public function ofPurchase(int $purchaseKey): ?EventWalkInCode
    {
        if (! $this->columns->areThere()) {
            return null;
        }
        $key = EventPurchase::query()->where('purchase_id', $purchaseKey)->value('event_walk_in_code_id');

        return $key === null ? null : EventWalkInCode::query()->whereKey((int) $key)->first();
    }

    /**
     * The refusal of a code that does not let a person in, one answer whatever the cause.
     */
    public static function refused(): Refusal
    {
        return new Refusal(RefusalCode::WalkInCodeRefused, 'This code no longer works. Ask the instructor for a new one.', 'The event walk-in code is wrong, of another event, or not open.');
    }

    /**
     * One page of an event's codes, newest first.
     *
     * @param  Event  $event  The event.
     * @param  PageRequest  $page  The page.
     * @return Page<EventWalkInCode>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Event $event, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = EventWalkInCode::query()->where('event_id', $event->id)->orderByDesc('id');

        /** @var Page<EventWalkInCode>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where each of some codes stands now, by the first that fits, in a fixed number of statements:
     *
     * - `used`: a confirmed registration, not canceled, names it, itself or through its purchase;
     * - `paying`: an open purchase names it, or a registration neither confirmed nor canceled;
     * - `open`: neither, and it has not run out, it is its maker's newest for the event, its maker still
     *   teaches the event and is not suspended, and the event's attendance is not submitted;
     * - `ended`: otherwise.
     *
     * @param  list<EventWalkInCode>  $codes  The codes.
     * @param  ?int  $lettingGo  The row key of a person whose own open purchases are not counted, as registering lets them go first; null for none.
     * @return array<int, EventWalkInCodeStanding> By the codes' row keys.
     */
    public function statusesOf(array $codes, ?int $lettingGo = null): array
    {
        if ($codes === []) {
            return [];
        }
        $now = CarbonImmutable::instance($this->days->now());
        $codeKeys = array_map(static fn (EventWalkInCode $code): int => $code->id, $codes);
        $eventKeys = array_values(array_unique(array_map(static fn (EventWalkInCode $code): int => $code->event_id, $codes)));
        $makerKeys = array_values(array_unique(array_map(static fn (EventWalkInCode $code): int => $code->made_by_person_id, $codes)));

        // The purchases that name a code, and where each stands.
        $purchaseCodes = [];
        foreach (EventPurchase::query()->whereIn('event_walk_in_code_id', $codeKeys)->get() as $eventPurchase) {
            $purchaseCodes[$eventPurchase->purchase_id] = (int) $eventPurchase->event_walk_in_code_id;
        }
        $paying = [];
        foreach (Purchase::query()->whereKey(array_keys($purchaseCodes))->get() as $purchase) {
            if ($this->purchases->stateOf($purchase) === PurchaseState::Open && ($lettingGo === null || $purchase->buyer_person_id !== $lettingGo)) {
                $paying[$purchaseCodes[$purchase->id]][] = $purchase->buyer_person_id;
            }
        }
        // The registrations that name a code, themselves or through their purchase.
        $used = [];
        $registrations = Registration::query()->whereNull('canceled_at')->where(static function (Builder $named) use ($codeKeys, $purchaseCodes): void {
            $named->whereIn('event_walk_in_code_id', $codeKeys)->orWhereIn('purchase_id', array_keys($purchaseCodes));
        })->orderBy('id')->get();
        foreach ($registrations as $registration) {
            $codeKey = $registration->event_walk_in_code_id ?? ($registration->purchase_id === null ? null : ($purchaseCodes[$registration->purchase_id] ?? null));
            if ($codeKey === null) {
                continue;
            }
            if ($registration->confirmed_at !== null) {
                $used[$codeKey] ??= $registration;
            } else {
                $paying[$codeKey][] = $registration->person_id;
            }
        }
        // Each maker's newest code of each event.
        $newest = [];
        foreach (EventWalkInCode::query()->whereIn('event_id', $eventKeys)->whereIn('made_by_person_id', $makerKeys)->selectRaw('event_id, made_by_person_id, max(id) as newest')->groupBy('event_id', 'made_by_person_id')->toBase()->get() as $row) {
            $newest[(int) $row->event_id.':'.(int) $row->made_by_person_id] = (int) $row->newest;
        }
        $lettingIn = $this->makersWhoLetIn($codes, $now);
        $submitted = [];
        foreach (Event::query()->whereKey($eventKeys)->whereNotNull('attendance_submitted_at')->pluck('id') as $eventKey) {
            $submitted[(int) $eventKey] = true;
        }

        $standings = [];
        foreach ($codes as $code) {
            $pair = $code->event_id.':'.$code->made_by_person_id;
            $status = match (true) {
                isset($used[$code->id]) => EventWalkInCodeStatus::Used,
                isset($paying[$code->id]) => EventWalkInCodeStatus::Paying,
                $code->expires_at > $now
                    && ($newest[$pair] ?? null) === $code->id
                    && isset($lettingIn[$pair])
                    && ! isset($submitted[$code->event_id]) => EventWalkInCodeStatus::Open,
                default => EventWalkInCodeStatus::Ended,
            };
            $standings[$code->id] = new EventWalkInCodeStanding($status, $status === EventWalkInCodeStatus::Used ? $used[$code->id] : null, $status === EventWalkInCodeStatus::Paying ? $paying[$code->id] : []);
        }

        return $standings;
    }

    /**
     * The makers of some codes who still let a person in with them, the one rule both where a code stands
     * and whether it still lifts what it lifts ask: a maker who still teaches the code's event and is not
     * suspended, in a fixed number of statements for each maker.
     *
     * @param  list<EventWalkInCode>  $codes  The codes.
     * @param  CarbonImmutable  $now  The moment asked about.
     * @return array<string, true> By `eventKey:makerKey`.
     */
    private function makersWhoLetIn(array $codes, CarbonImmutable $now): array
    {
        $eventKeys = array_values(array_unique(array_map(static fn (EventWalkInCode $code): int => $code->event_id, $codes)));
        $makerKeys = array_values(array_unique(array_map(static fn (EventWalkInCode $code): int => $code->made_by_person_id, $codes)));
        $suspended = array_fill_keys($this->suspensions->suspendedAt($makerKeys, $now), true);
        $lettingIn = [];
        foreach ($makerKeys as $makerKey) {
            if (isset($suspended[$makerKey])) {
                continue;
            }
            foreach ($this->teaching->taughtOf($makerKey, $eventKeys) as $eventKey) {
                $lettingIn[$eventKey.':'.$makerKey] = true;
            }
        }

        return $lettingIn;
    }

    /**
     * Why no code is made for an event, locked; null where one is.
     *
     * @param  Event  $event  The event.
     */
    private static function refusalOf(Event $event): ?Refusal
    {
        if ($event->state() === EventState::Canceled) {
            return EventBook::canceled();
        }
        if ($event->state() === EventState::Private || $event->registration !== EventRegistration::Here) {
            return new Refusal(RefusalCode::RegistrationNotHere, 'Nobody registers for this event here, so nobody is let in with a code.', "The event is private or its registration is {$event->registration->value}.");
        }
        if ($event->attendance_submitted_at !== null) {
            return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance for this event is submitted, so nobody more is let in.', 'The event\'s attendance is submitted.');
        }

        return null;
    }
}
