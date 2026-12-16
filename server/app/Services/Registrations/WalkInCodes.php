<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\SuspensionRepository;
use App\Contracts\RandomSource;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\Sessions\Teaching;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Registrations\WalkInCodeStatus;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPurchase;
use App\Models\Registrations\WalkInCode;
use App\Models\Sessions\Session;
use App\Services\Purchases\Purchases;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\MadeWalkInCode;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Registrations\WalkInCodeState;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Session walk-in codes (docs/design.md EVT-40): the one place a code is made, and where each code stands,
 * worked out each time and never stored ({@see statusesOf()}).
 *
 * An instructor's press makes a code for a session they teach, good for one registration until it runs
 * out: a person and the people they register with them, at most the seats any one registration takes. Its
 * secret, 256 random bits, is shown once, in the answer of the press alone, and kept only as a fingerprint,
 * as a purchase's is: its id alone is no credential. A new press ends the instructor's earlier code for the
 * session that nobody used, by the rule of where a code stands, with nothing stored. The codes one person
 * makes are counted by the rate limit class `walkInCode`, a code made and never a refused call
 * ({@see MadeLimit}).
 *
 * A person registers with a code by sending its id and its secret ({@see sent()}). Both ways of registering
 * ask whether it works for the session under the session's row lock, after the caller's own earlier purchase
 * with it is let go ({@see refusalAt()}), so of two people at once one has its seat and the other is
 * refused. The check before a purchase that holds one is paid asks whether it still lifts what it lifts
 * ({@see lifts()}).
 */
final readonly class WalkInCodes
{
    /** How many random bytes a code's secret has: 256 bits. */
    public const int SECRET_BYTES = 32;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a code is made in. Its default connection is asked at each call.
     * @param  Teaching  $teaching  Whether its maker teaches the session, asked again under the session's lock.
     * @param  SuspensionRepository  $suspensions  Whether its maker is suspended.
     * @param  Purchases  $purchases  Where a purchase that names a code stands.
     * @param  RandomSource  $random  The secret.
     * @param  SettingsReader  $settings  How long a code is good for.
     * @param  MadeLimit  $made  Counts each code made against the person's number an hour.
     * @param  FailureLimit  $failures  Records a wrong secret.
     * @param  SessionDays  $days  The moment now.
     * @param  CursorPager  $pager  Pages a list.
     * @param  LoggerInterface  $log  The log.
     * @param  WalkInCodeColumns  $columns  Whether a purchase and a registration name their code yet.
     * @param  SessionRules  $rules  How a person comes to the session, its program's.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Teaching $teaching,
        private SuspensionRepository $suspensions,
        private Purchases $purchases,
        private RandomSource $random,
        private SettingsReader $settings,
        private MadeLimit $made,
        private FailureLimit $failures,
        private SessionDays $days,
        private CursorPager $pager,
        private LoggerInterface $log,
        private WalkInCodeColumns $columns,
        private SessionRules $rules,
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
    public function find(string $publicId): ?WalkInCode
    {
        return PublicId::isWellFormed($publicId) ? WalkInCode::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * Make a code for a session, with the session locked: its maker is asked again to teach it, and it is to
     * take registrations here, be neither canceled nor private, and have its attendance not submitted.
     *
     * @param  Session  $session  The session, which the person teaches.
     * @param  Person  $by  The instructor who pressed.
     * @return MadeWalkInCode|Refusal A refusal: `permissionMissing` at the records for a person who no
     *                                longer teaches it, as the permission step answers one, which the
     *                                operation marks; `sessionCanceled`;
     *                                `registrationNotHere` for a session that is private or not
     *                                registered for here; `attendanceSubmitted`.
     */
    public function make(Session $session, Person $by): MadeWalkInCode|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $by): MadeWalkInCode|Refusal {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            // Asked again under the lock, so a person taken off the session meanwhile makes nothing.
            if (! $this->teaching->isSessionInstructor($by->id, $locked->id)) {
                return StandardRefusals::recordRefused(Permission::EventsWalkInCodeMineCreate);
            }
            $refusal = $this->refusalOf($locked);
            if ($refusal !== null) {
                return $refusal;
            }
            $now = CarbonImmutable::instance($this->days->now());
            $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
            $code = new WalkInCode([
                'session_id' => $locked->id,
                'made_by_person_id' => $by->id,
                'secret_fingerprint' => self::fingerprint($secret),
                'expires_at' => $now->addSeconds(max(60, $this->settings->integer(RegistrationSettings::WALK_IN_CODE_SECONDS))),
            ]);
            $code->save();
            $this->made->countMade(RateLimitClass::WalkInCode, $by->publicId());
            $this->log->info('A walk-in code was made', ['walkInCodeId' => $code->public_id, 'sessionId' => $locked->public_id]);

            return new MadeWalkInCode($code, $secret);
        });
    }

    /**
     * Whether a secret is a code's own: true, or the refusal `notFound`, exactly as for a code that does not
     * exist, once the wrong secret is written as a refused credential against the caller's address; the
     * rate limit step counts the refusal once, as a failure of the operation's class.
     *
     * @param  WalkInCode  $code  The code its path names.
     * @param  string  $secret  The secret sent.
     * @param  string  $callerAddress  The caller's address.
     */
    public function proven(WalkInCode $code, #[\SensitiveParameter] string $secret, string $callerAddress): true|Refusal
    {
        if (hash_equals($code->secret_fingerprint, self::fingerprint($secret))) {
            return true;
        }
        $this->failures->recordRefusedCredential($callerAddress);

        return StandardRefusals::notFound();
    }

    /**
     * The code a person sends to register with, once its secret is proven: the refusal `walkInCodeRefused`
     * for an id that names no code or a secret not its own, each written as a refused credential against the
     * caller's address; the rate limit step counts the refusal once, as a failure of the operation's class.
     *
     * @param  string  $publicId  The code's id, as sent.
     * @param  string  $secret  Its secret, as sent.
     * @param  string  $callerAddress  The caller's address.
     */
    public function sent(string $publicId, #[\SensitiveParameter] string $secret, string $callerAddress): WalkInCode|Refusal
    {
        $code = $this->find($publicId);
        $fingerprint = self::fingerprint($secret);
        if ($code !== null && hash_equals($code->secret_fingerprint, $fingerprint)) {
            return $code;
        }

        $this->failures->recordRefusedCredential($callerAddress);

        return self::refused();
    }

    /**
     * Why a code does not let a person into a session now; null where it does: it is the session's own and
     * `open`. Asked under the session's row lock, after the caller's own earlier purchase with it is let go.
     *
     * @param  WalkInCode  $code  The code, its secret proven.
     * @param  Session  $session  The session registered for, locked.
     */
    public function refusalAt(WalkInCode $code, Session $session): ?Refusal
    {
        if ($code->session_id !== $session->id || $this->statusesOf([$code])[$code->id]->status !== WalkInCodeStatus::Open) {
            return self::refused();
        }

        return null;
    }

    /**
     * Whether a code that a purchase holds still lifts what it lifts, as the check before the purchase is
     * paid asks it: its attendance is not submitted, and its maker still teaches the session and is not
     * suspended, by the same rule as where the code stands ({@see makersWhoLetIn()}). Whether the code has
     * run out is not asked: the purchase holds its seat for its own time.
     *
     * @param  WalkInCode  $code  The code.
     * @param  Session  $session  The session of the purchase.
     */
    public function lifts(WalkInCode $code, Session $session): bool
    {
        return $code->session_id === $session->id
            && $session->attendance_submitted_at === null
            && isset($this->makersWhoLetIn([$code], CarbonImmutable::instance($this->days->now()))[$code->session_id.':'.$code->made_by_person_id]);
    }

    /**
     * Whether a code would let a person in if they pressed now, as their read of it asks: it is `open`, or
     * is `paying` only by their own open purchases, which registering lets go first.
     *
     * @param  WalkInCode  $code  The code.
     * @param  Person  $person  The person signed in.
     */
    public function worksFor(WalkInCode $code, Person $person): bool
    {
        return $this->statusesOf([$code], $person->id)[$code->id]->status === WalkInCodeStatus::Open;
    }

    /**
     * The code a purchase of seats was opened with; null for none, and for every purchase while the
     * column that names it is pending.
     *
     * @param  int  $purchaseKey  The purchase's row key.
     */
    public function ofPurchase(int $purchaseKey): ?WalkInCode
    {
        if (! $this->columns->areThere()) {
            return null;
        }
        $key = SessionPurchase::query()->where('purchase_id', $purchaseKey)->value('walk_in_code_id');

        return $key === null ? null : WalkInCode::query()->whereKey((int) $key)->first();
    }

    /**
     * The refusal of a code that does not let a person in, one answer whatever the cause.
     */
    public static function refused(): Refusal
    {
        return new Refusal(RefusalCode::WalkInCodeRefused, 'This code no longer works. Ask the instructor for a new one.', 'The walk-in code is wrong, of another event, or not open.');
    }

    /**
     * One page of a session's codes, newest first.
     *
     * @param  Session  $session  The session.
     * @param  PageRequest  $page  The page.
     * @return Page<WalkInCode>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Session $session, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = WalkInCode::query()->where('session_id', $session->id)->orderByDesc('id');

        /** @var Page<WalkInCode>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where each of some codes stands now, by the first that fits, in a fixed number of statements:
     *
     * - `used`: a confirmed registration, not canceled, names it, itself or through its purchase, and every
     *   such registration is kept, in the order made;
     * - `paying`: an open purchase names it, or a registration neither confirmed nor canceled, whose payer
     *   is whoever registered it;
     * - `open`: neither, and it has not run out, it is its maker's newest for the session, its maker still
     *   teaches the session and is not suspended, and the session's attendance is not submitted;
     * - `ended`: otherwise.
     *
     * @param  list<WalkInCode>  $codes  The codes.
     * @param  ?int  $lettingGo  The row key of a person whose own open purchases are not counted, as registering lets them go first; null for none.
     * @return array<int, WalkInCodeState> By the codes' row keys.
     */
    public function statusesOf(array $codes, ?int $lettingGo = null): array
    {
        if ($codes === []) {
            return [];
        }
        $now = CarbonImmutable::instance($this->days->now());
        $codeKeys = array_map(static fn (WalkInCode $code): int => $code->id, $codes);
        $sessionKeys = array_values(array_unique(array_map(static fn (WalkInCode $code): int => $code->session_id, $codes)));
        $makerKeys = array_values(array_unique(array_map(static fn (WalkInCode $code): int => $code->made_by_person_id, $codes)));

        // The purchases that name a code, and where each stands.
        $purchaseCodes = [];
        foreach (SessionPurchase::query()->whereIn('walk_in_code_id', $codeKeys)->get() as $sessionPurchase) {
            $purchaseCodes[$sessionPurchase->purchase_id] = (int) $sessionPurchase->walk_in_code_id;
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
            $named->whereIn('walk_in_code_id', $codeKeys)->orWhereIn('purchase_id', array_keys($purchaseCodes));
        })->orderBy('id')->get();
        foreach ($registrations as $registration) {
            $codeKey = $registration->walk_in_code_id ?? ($registration->purchase_id === null ? null : ($purchaseCodes[$registration->purchase_id] ?? null));
            if ($codeKey === null) {
                continue;
            }
            if ($registration->confirmed_at !== null) {
                $used[$codeKey][] = $registration;
            } else {
                // Whoever registered it pays for it: a guardian paying for children reads the code as theirs.
                $paying[$codeKey][] = $registration->registered_by_person_id;
            }
        }
        // Each maker's newest code of each session.
        $newest = [];
        foreach (WalkInCode::query()->whereIn('session_id', $sessionKeys)->whereIn('made_by_person_id', $makerKeys)->selectRaw('session_id, made_by_person_id, max(id) as newest')->groupBy('session_id', 'made_by_person_id')->toBase()->get() as $row) {
            $newest[(int) $row->session_id.':'.(int) $row->made_by_person_id] = (int) $row->newest;
        }
        $lettingIn = $this->makersWhoLetIn($codes, $now);
        $submitted = [];
        foreach (Session::query()->whereKey($sessionKeys)->whereNotNull('attendance_submitted_at')->pluck('id') as $sessionKey) {
            $submitted[(int) $sessionKey] = true;
        }

        $standings = [];
        foreach ($codes as $code) {
            $pair = $code->session_id.':'.$code->made_by_person_id;
            $status = match (true) {
                isset($used[$code->id]) => WalkInCodeStatus::Used,
                isset($paying[$code->id]) => WalkInCodeStatus::Paying,
                $code->expires_at > $now
                    && ($newest[$pair] ?? null) === $code->id
                    && isset($lettingIn[$pair])
                    && ! isset($submitted[$code->session_id]) => WalkInCodeStatus::Open,
                default => WalkInCodeStatus::Ended,
            };
            $standings[$code->id] = new WalkInCodeState($status, $status === WalkInCodeStatus::Used ? $used[$code->id] : [], $status === WalkInCodeStatus::Paying ? $paying[$code->id] : []);
        }

        return $standings;
    }

    /**
     * The makers of some codes who still let a person in with them, the one rule both where a code stands
     * and whether it still lifts what it lifts ask: a maker who still teaches the code's session and is not
     * suspended, in a fixed number of statements for each maker.
     *
     * @param  list<WalkInCode>  $codes  The codes.
     * @param  CarbonImmutable  $now  The moment asked about.
     * @return array<string, true> By `sessionKey:makerKey`.
     */
    private function makersWhoLetIn(array $codes, CarbonImmutable $now): array
    {
        $sessionKeys = array_values(array_unique(array_map(static fn (WalkInCode $code): int => $code->session_id, $codes)));
        $makerKeys = array_values(array_unique(array_map(static fn (WalkInCode $code): int => $code->made_by_person_id, $codes)));
        $suspended = array_fill_keys($this->suspensions->listSuspendedAt($makerKeys, $now), true);
        $lettingIn = [];
        foreach ($makerKeys as $makerKey) {
            if (isset($suspended[$makerKey])) {
                continue;
            }
            foreach ($this->teaching->listTaught($makerKey, $sessionKeys) as $sessionKey) {
                $lettingIn[$sessionKey.':'.$makerKey] = true;
            }
        }

        return $lettingIn;
    }

    /**
     * Why no code is made for a session, locked; null where one is.
     *
     * @param  Session  $session  The session.
     */
    private function refusalOf(Session $session): ?Refusal
    {
        if ($session->state() === SessionState::Canceled) {
            return SessionRepository::canceled();
        }
        $registration = $this->rules->one($session)->program->registration;
        if ($session->state() === SessionState::Private || $registration !== SessionRegistration::Here) {
            return new Refusal(RefusalCode::RegistrationNotHere, 'Nobody registers for this event here, so nobody is let in with a code.', "The event is private or its registration is {$registration->value}.");
        }
        if ($session->attendance_submitted_at !== null) {
            return new Refusal(RefusalCode::AttendanceSubmitted, 'Attendance for this event is submitted, so nobody more is let in.', 'The event\'s attendance is submitted.');
        }

        return null;
    }
}
