<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Registrations\WaitlistEntryEnd;
use App\Enums\Sessions\WaitlistMode;
use App\Jobs\NoShows\SendBlockedRegistrationNotice;
use App\Jobs\Registrations\SendWaitlistNotice;
use App\Models\People\Person;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipDays;
use App\Services\Purchases\Purchases;
use App\Services\RateLimits\AfterTransactions;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionTermsReader;
use App\Services\Sessions\WaitlistModes;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\SeatsTaken;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * Sessions' waitlists (docs/design.md EVT-31, EVT-6): the one place a place on one is made, offered a seat,
 * told of a seat that opened, and ended. A place makes no person, no purchase and no invoice. A session's
 * waiting list works in one of two ways. Offered in turn: while anyone waits, the seats the list asks are
 * counted as taken, so the session reads as full to everyone else; a seat that frees is offered to the first
 * place that fits, for that place alone, or, close to the close of registration, to every place that fits
 * together, and the first of them to take it has it. Taking it is the purchase's from then on. Everyone
 * told: nothing is held for a place; a seat that frees is told once to each place waiting, and whoever
 * signs up first by the ordinary registration or purchase has it, for a set time those waiting alone
 * ({@see WaitlistOpenings}). Every act here runs under the session's lock, the order every path that takes a
 * seat keeps.
 */
final readonly class Waitlists
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  RegistrationChecks  $checks  The checks of joining, as registering asks them.
     * @param  WaitlistReader  $reader  Where each place stands.
     * @param  SeatsTaken  $seats  The seats taken but the waitlist's.
     * @param  SessionRepository  $sessions  A session's rules.
     * @param  SessionTermsReader  $terms  When registration closes.
     * @param  Purchases  $purchases  The keyed digest of a caller's address.
     * @param  HookAnnouncer  $hooks  Announces a seat offered.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  SettingsReader  $settings  The lengths of an offer and the bound for one address.
     * @param  MembershipDays  $days  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  WaitlistModes  $modes  The way each session's waiting list works.
     * @param  WaitlistOpenings  $openings  The seats free at a session.
     * @param  AfterTransactions  $after  Pushes the email to an address refused once the call's transaction has ended.
     * @param  KeyColumns  $keyColumns  Writes who ended a place, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RegistrationChecks $checks,
        private WaitlistReader $reader,
        private SeatsTaken $seats,
        private SessionRepository $sessions,
        private SessionTermsReader $terms,
        private Purchases $purchases,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private MembershipDays $days,
        private LoggerInterface $log,
        private WaitlistModes $modes,
        private WaitlistOpenings $openings,
        private AfterTransactions $after,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Join a session's waitlist, under its lock: the checks of registering for the session, the audience and a
     * person registered already; then `sessionNotFull` where seats are still free. A place not ended for the
     * same person or address at that session is answered as it stands, so the answer is the same whatever is
     * on file. A caller's address holds a bounded number of places not ended at one session. A place of an
     * address is sent its notice, once.
     *
     * @param  Session  $session  The session.
     * @param  ?Person  $person  Who joins; null for a caller nobody signed in, who sends an email.
     * @param  ?string  $email  The email typed by a caller nobody signed in; null for a person.
     * @param  int  $quantity  The seats wanted, 1 to 9.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @param  ?string  $levelId  The pricing level waited for, where the session limits its seats by its levels (EVT-31); null otherwise.
     * @return SessionWaitlistEntry|Refusal A refusal: `invalidArgument` naming `pricingLevelId` where the session waits
     *                                      by level and none is named; `unknownReference` naming it for a level
     *                                      it does not offer; `sessionNotFull` for a level with no number; what
     *                                      {@see RegistrationChecks::joinRefusal()} refuses, `emailRefused`
     *                                      among it, after which the email to the address is pushed;
     *                                      `overLimit` past the places one address holds there.
     */
    public function join(Session $session, ?Person $person, ?string $email, int $quantity, string $callerAddress, ?string $levelId = null): SessionWaitlistEntry|Refusal
    {
        $address = $person === null && $email !== null ? mb_strtolower(trim($email)) : null;
        $rules = $this->sessions->rulesOf($session);
        $level = null;
        if ($rules->limitedByLevels()) {
            if ($levelId === null) {
                return StandardRefusals::invalidArgument(['pricingLevelId' => 'Choose the option to wait for.'], 'The event waits by pricing level, and none was named.');
            }
            $level = $rules->level($levelId);
            if ($level === null || $level->retired) {
                return new Refusal(RefusalCode::UnknownReference, 'That option is not offered any more. Choose another.', 'The pricing level named is not one the event offers.', ['pricingLevelId' => 'Not an option of this event.']);
            }
            if ($level->limit === null) {
                return new Refusal(RefusalCode::SessionNotFull, 'That option is never sold out. Register instead.', 'The pricing level has no number, so it has no waiting list.', ['pricingLevelId' => 'Register instead.']);
            }
        }
        $joined = $this->joining($session, $person, $address, $quantity, $callerAddress, $level);
        if ($joined instanceof Refusal && $joined->code === RefusalCode::EmailRefused && $email !== null) {
            // Pushed once the outermost transaction has ended, since the refusal rolls the call back.
            $this->after->run(function () use ($email): void {
                $this->jobs->dispatch(new SendBlockedRegistrationNotice($email));
            });
        }

        return $joined;
    }

    /**
     * Joining, inside its transaction.
     *
     * @param  Session  $session  The session.
     * @param  ?Person  $person  Who joins; null for a caller nobody signed in.
     * @param  ?string  $address  The address typed, in lower case; null for a person.
     * @param  int  $quantity  The seats wanted.
     * @param  string  $callerAddress  The caller's address.
     * @param  ?PricingLevelDetails  $level  The level waited for; null for the session's one list.
     */
    private function joining(Session $session, ?Person $person, ?string $address, int $quantity, string $callerAddress, ?PricingLevelDetails $level): SessionWaitlistEntry|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($session, $person, $address, $quantity, $callerAddress, $level): SessionWaitlistEntry|Refusal {
                $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                $standing = SessionWaitlistEntry::query()->where('session_id', $locked->id)->whereNull('ended_at')
                    ->where($person !== null ? 'person_id' : 'address', $person !== null ? $person->id : $address)->first();
                if ($standing !== null) {
                    return $standing;
                }
                $refusal = $this->checks->joinRefusal($locked, $person, $quantity, $address, $level);
                if ($refusal !== null) {
                    return $refusal;
                }
                $digest = $this->purchases->addressDigest($callerAddress);
                $held = SessionWaitlistEntry::query()->where('session_id', $locked->id)->whereNull('ended_at')->where('caller_digest', $digest)->count();
                if ($held >= $this->settings->integer(RegistrationSettings::WAITLIST_ENTRIES_PER_ADDRESS)) {
                    $this->log->warning('A place on a waitlist refused past the bound for one address', ['sessionId' => $locked->public_id]);
                    $over = StandardRefusals::overLimit();

                    return new Refusal($over->code, 'Too many places on this waitlist were taken from here. Try again later, or ask an admin.', 'One address holds the most places not ended on this event\'s waitlist (SEC-13).');
                }
                $entry = new SessionWaitlistEntry([
                    'session_id' => $locked->id,
                    'pricing_level_id' => $level?->key,
                    'person_id' => $person?->id,
                    'address' => $address,
                    'caller_digest' => $digest,
                    'quantity' => $quantity,
                    'offer_expires_at' => null,
                    'offer_shared' => false,
                    'offer_reminded_at' => null,
                    'offers_missed' => 0,
                    'ended_at' => null,
                    'ended_as' => null,
                    'ended_by_person_id' => null,
                    'purchase_id' => null,
                    'opening_told_at' => null,
                ]);
                $entry->save();
                if ($address !== null) {
                    $this->jobs->dispatch(new SendWaitlistNotice(WaitlistNotices::JOINED, $entry->public_id));
                }
                $this->log->info('A place on a waitlist was taken', ['sessionWaitlistEntryId' => $entry->public_id, 'sessionId' => $locked->public_id]);

                return $entry;
            });
        } catch (UniqueConstraintViolationException) {
            // Two joins of one person or address at once: the second answers the place the first made.
            return SessionWaitlistEntry::query()->where('session_id', $session->id)->whereNull('ended_at')
                ->where($person !== null ? 'person_id' : 'address', $person !== null ? $person->id : $address)->firstOrFail();
        }
    }

    /**
     * Leave a waitlist, under the session's lock: the place ends as left. With a live offer this declines the
     * seat, and it is offered on in the same transaction from the place after it, or, where everyone waiting
     * is told, told to the places waiting. One ended is answered as
     * it stands.
     *
     * @param  SessionWaitlistEntry  $entry  The place.
     * @param  ActedBy  $by  Who leaves it, the admin or the integration key that removes it, or nobody for a link's token of an address.
     */
    public function leave(SessionWaitlistEntry $entry, ActedBy $by): SessionWaitlistEntry
    {
        return $this->connections->connection()->transaction(function () use ($entry, $by): SessionWaitlistEntry {
            $session = Session::query()->whereKey($entry->session_id)->lockForUpdate()->firstOrFail();
            $locked = SessionWaitlistEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_at !== null) {
                return $locked;
            }
            $declines = $this->reader->offerLive($locked);
            // Question 1 of the design, as recommended: saying no to an offered seat is leaving the list.
            // The place ends as left, and the seat passes on at once.
            $this->end($locked, WaitlistEntryEnd::Left, $by);
            if ($declines) {
                $this->offer($session, $locked);
                $this->tell($session);
            }

            return $locked;
        });
    }

    /**
     * End, as accepted, the place a person holds at a session with a live offer, or, where everyone waiting is
     * told, the place they hold waiting, where they took the seat by registering or by a purchase of their
     * own; or any place the person holds, where an admin or a key registers them: inside that act's
     * transaction, under the session's lock.
     * Taking the seat ends the place whether or not the purchase is then paid (question 2 of the design,
     * as recommended): a purchase that runs out leaves the person off the list, and the seat goes on.
     *
     * @param  SessionWaitlistEntry  $entry  The place, its offer live unless an admin or a key registers its person.
     * @param  ActedBy  $by  Who took the seat, the admin or the integration key that registered the person, or the system for a link's token of an address.
     * @param  ?int  $purchaseKey  The purchase opened for the seat; null for a registration made at once.
     */
    public function accepted(SessionWaitlistEntry $entry, ActedBy $by, ?int $purchaseKey): void
    {
        $locked = SessionWaitlistEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
        if ($locked->ended_at !== null) {
            return;
        }
        $locked->purchase_id = $purchaseKey;
        $this->end($locked, WaitlistEntryEnd::Accepted, $by);
    }

    /**
     * End as left the later of two places not ended at one session that a merge would leave on one person, so
     * the person kept holds one place there (MEM-14): inside the merge's transaction, before the people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = SessionWaitlistEntry::query()->where('person_id', $to->id)->whereNull('ended_at')->get()->keyBy('session_id');
        foreach (SessionWaitlistEntry::query()->where('person_id', $from->id)->whereNull('ended_at')->orderBy('id')->get() as $entry) {
            $other = $kept->get($entry->session_id);
            if ($other instanceof SessionWaitlistEntry) {
                $this->end($other->id > $entry->id ? $other : $entry, WaitlistEntryEnd::Left, ActedBy::system());
            }
        }
    }

    /**
     * Offer the seats free at a session to its waitlist, under its lock (EVT-31): the free seats are the
     * limit less the registrations, the held seats and the live offers that are not shared. The places
     * waiting are walked in order of joining, after the one given, and each that asks no more than is free
     * is offered its whole quantity until the earlier of the offer's length from now and the close of
     * registration. Inside the setting's seconds of that close, every place waiting that fits is given a
     * shared offer until the close, and the first of them to take it has it. Each offer announces its hook
     * and pushes its notice. A session whose waiting list tells everyone is offered nothing.
     *
     * @param  Session  $session  The session, locked.
     * @param  ?SessionWaitlistEntry  $after  The place the walk starts after; null for the top.
     * @return int How many places were offered a seat.
     */
    public function offer(Session $session, ?SessionWaitlistEntry $after = null): int
    {
        $rules = $this->sessions->rulesOf($session);
        if (! $rules->limitedByLevels()) {
            return $this->offerIn($session, null, $after);
        }
        $offered = 0;
        foreach ($rules->levelsWithLists() as $level) {
            if ($after === null || $after->pricing_level_id === $level->key) {
                $offered += $this->offerIn($session, $level, $after);
            }
        }

        return $offered;
    }

    /**
     * Offer the seats free on one list: the session's, or one pricing level's (EVT-31).
     *
     * @param  Session  $session  The session, locked.
     * @param  ?PricingLevelDetails  $level  The level whose list is offered; null for the session's one list.
     * @param  ?SessionWaitlistEntry  $after  The place the walk starts after; null for the top.
     * @return int How many places were offered a seat.
     */
    private function offerIn(Session $session, ?PricingLevelDetails $level, ?SessionWaitlistEntry $after): int
    {
        $limit = $level === null ? $this->sessions->rulesOf($session)->seats : $level->limit;
        if ($limit === null || $this->modes->of($session) === WaitlistMode::Everyone || $this->checks->openRefusal($session) !== null) {
            return 0;
        }
        $closesAt = $this->terms->termsOf($session)->closesAt;
        $now = $this->days->now();
        $free = $this->freeForOffers($session, $level, $limit);
        $together = $closesAt->getTimestamp() - $now->getTimestamp() <= $this->settings->integer(RegistrationSettings::WAITLIST_TOGETHER_SECONDS);
        $until = $together ? $closesAt : min($closesAt, $now->modify('+'.$this->settings->integer(RegistrationSettings::WAITLIST_OFFER_SECONDS).' seconds'));
        $offered = 0;
        $waiting = SessionWaitlistEntry::query()->where('session_id', $session->id)->where('pricing_level_id', $level?->key)->whereNull('ended_at')
            ->where('id', '>', $after->id ?? 0)->orderBy('id')->lockForUpdate()->get();
        foreach ($waiting as $entry) {
            if ($free <= 0) {
                break;
            }
            if ($this->reader->offerLive($entry) || $entry->quantity > $free) {
                continue;
            }
            $entry->offer_expires_at = CarbonImmutable::instance($until);
            $entry->offer_shared = $together;
            $entry->offer_reminded_at = null;
            $entry->save();
            if (! $together) {
                $free -= $entry->quantity;
            }
            $this->hooks->announce(HookName::RegistrationWaitlistOffered, ['sessionWaitlistEntryId' => $entry->public_id, 'sessionId' => $session->public_id]);
            $this->jobs->dispatch(new SendWaitlistNotice(WaitlistNotices::OFFERED, $entry->public_id, $entry->offer_expires_at->format('U.u')));
            $offered++;
        }

        return $offered;
    }

    /**
     * The seats free on one list for its offers: the limit less the seats taken but the waitlist's and the
     * live offers that are not shared.
     *
     * @param  Session  $session  The session, locked.
     * @param  ?PricingLevelDetails  $level  The level whose list it is; null for the session's one list.
     * @param  int  $limit  The list's limit: the session's, or the level's number.
     */
    private function freeForOffers(Session $session, ?PricingLevelDetails $level, int $limit): int
    {
        if ($level === null) {
            return $limit - ($this->seats->without([RegistrationChecks::WAITLIST_SEATS], [$session->id])[$session->id] ?? 0) - $this->reader->offeredSeats($session);
        }

        return $limit - ($this->seats->ofLevels([$session->id], [RegistrationChecks::WAITLIST_SEATS])[$session->id][$level->key] ?? 0) - $this->reader->offeredSeats($session, null, $level->key);
    }

    /**
     * One run of the job: each session that has places not ended and still takes registrations, each in a
     * transaction of its own ({@see run()}).
     *
     * @return int How many sessions were run.
     */
    public function runAll(): int
    {
        $keys = SessionWaitlistEntry::query()->whereNull('ended_at')->distinct()->orderBy('session_id')->pluck('session_id')->all();
        $run = 0;
        foreach (Session::query()->whereKey($keys)->orderBy('id')->get() as $session) {
            if ($this->checks->openRefusal($session) === null) {
                $this->run($session);
                $run++;
            }
        }

        return $run;
    }

    /**
     * One run of the job for one session, in a transaction of its own under the session's lock: each offer whose
     * time has passed is cleared, counted as missed and told, and the seat is offered from the place after
     * it; each shared offer that no longer fits is cleared and told, and is not counted; the routine then
     * runs from the top, and, where everyone waiting is told, the places waiting are told of a seat open
     * ({@see tell()}); and each live offer that is not shared, within the reminder's seconds of its end
     * and not yet reminded, is marked and sent its reminder. Nothing it does decides what is live or free.
     *
     * @param  Session  $session  The session.
     */
    public function run(Session $session): void
    {
        $this->connections->connection()->transaction(function () use ($session): void {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $now = $this->days->now();
            $entries = SessionWaitlistEntry::query()->where('session_id', $locked->id)->whereNull('ended_at')->whereNotNull('offer_expires_at')->orderBy('id')->lockForUpdate()->get();
            foreach ($entries as $read) {
                // Read again: an offer passed on from an earlier place may have been given to this one.
                $entry = SessionWaitlistEntry::query()->whereKey($read->id)->firstOrFail();
                if ($entry->offer_expires_at === null || $entry->offer_expires_at > $now) {
                    continue;
                }
                $shared = $entry->offer_shared;
                $this->clearOffer($entry, ! $shared);
                if (! $shared) {
                    $this->offer($locked, $entry);
                }
            }
            $rules = $this->sessions->rulesOf($locked);
            foreach (SessionWaitlistEntry::query()->where('session_id', $locked->id)->whereNull('ended_at')->where('offer_shared', true)->orderBy('id')->get() as $entry) {
                $level = $entry->pricing_level_id === null ? null : $rules->levelOfKey($entry->pricing_level_id);
                $limit = $level === null ? $rules->seats : $level->limit;
                $free = $limit === null ? 0 : $this->freeForOffers($locked, $level, $limit);
                if ($this->reader->offerLive($entry) && $entry->quantity > $free) {
                    $this->clearOffer($entry, false);
                }
            }
            $this->offer($locked);
            $this->tell($locked);
            $remindBy = $now->modify('+'.$this->settings->integer(RegistrationSettings::WAITLIST_REMINDER_SECONDS).' seconds');
            foreach (SessionWaitlistEntry::query()->where('session_id', $locked->id)->whereNull('ended_at')->where('offer_shared', false)->whereNull('offer_reminded_at')->whereNotNull('offer_expires_at')->orderBy('id')->get() as $entry) {
                if ($this->reader->offerLive($entry) && $entry->offer_expires_at !== null && $entry->offer_expires_at <= $remindBy) {
                    $entry->offer_reminded_at = CarbonImmutable::instance($now);
                    $entry->save();
                    $this->jobs->dispatch(new SendWaitlistNotice(WaitlistNotices::REMINDER, $entry->public_id, $entry->offer_expires_at->format('U.u')));
                }
            }
        });
    }

    /**
     * Tell the places waiting at a session whose waiting list tells everyone of a seat open, under its lock
     * (EVT-31): where a seat is free, each place waiting that holds no live offer and was not told of this
     * opening is marked told now and pushed its notice, once; where none is free, or the list offers in
     * turn, the marks are cleared, so the next opening is told again to everyone.
     *
     * @param  Session  $session  The session, locked.
     * @return int How many places were told.
     */
    public function tell(Session $session): int
    {
        $rules = $this->sessions->rulesOf($session);
        if (! $rules->limitedByLevels()) {
            return $this->tellIn($session, null);
        }
        $told = 0;
        foreach ($rules->levelsWithLists() as $level) {
            $told += $this->tellIn($session, $level);
        }

        return $told;
    }

    /**
     * Tell one list of a seat open: the session's, or one pricing level's.
     *
     * @param  Session  $session  The session, locked.
     * @param  ?PricingLevelDetails  $level  The level whose list is told; null for the session's one list.
     * @return int How many places were told.
     */
    private function tellIn(Session $session, ?PricingLevelDetails $level): int
    {
        $free = $this->openings->free($session, $level);
        if ($free === null || $free <= 0 || $this->modes->of($session) !== WaitlistMode::Everyone || $this->checks->openRefusal($session) !== null) {
            $this->clearTold($session, $level);

            return 0;
        }
        $now = CarbonImmutable::instance($this->days->now());
        $told = 0;
        foreach (SessionWaitlistEntry::query()->where('session_id', $session->id)->where('pricing_level_id', $level?->key)->whereNull('ended_at')->whereNull('opening_told_at')->orderBy('id')->lockForUpdate()->get() as $entry) {
            if ($this->reader->offerLive($entry)) {
                continue;
            }
            $entry->opening_told_at = $now;
            $entry->save();
            $this->jobs->dispatch(new SendWaitlistNotice(WaitlistNotices::OPENED, $entry->public_id, $now->format('U.u')));
            $told++;
        }
        if ($told > 0) {
            $this->log->info('The places on a waitlist were told of a seat open', ['sessionId' => $session->public_id, 'told' => $told]);
        }

        return $told;
    }

    /**
     * After seats were taken at a session by registering or a purchase, inside that act's transaction under
     * the session's lock, where its waiting list tells everyone: the place the taker held waiting ends as
     * accepted, and, where the session is full again, every place's mark of being told is cleared, so the next
     * opening is told to everyone. The others keep their places.
     *
     * @param  Session  $session  The session, locked.
     * @param  ?SessionWaitlistEntry  $standing  The place the taker held waiting; null for none.
     * @param  ActedBy  $by  Who took the seats: a person, the admin or the integration key that registered them, or the system for a buyer typed.
     * @param  ?int  $purchaseKey  The purchase opened for the seats; null for a registration made at once.
     */
    public function taken(Session $session, ?SessionWaitlistEntry $standing, ActedBy $by, ?int $purchaseKey): void
    {
        if ($this->modes->of($session) !== WaitlistMode::Everyone) {
            return;
        }
        if ($standing !== null) {
            $this->accepted($standing, $by, $purchaseKey);
        }
        $rules = $this->sessions->rulesOf($session);
        foreach ($rules->limitedByLevels() ? $rules->levelsWithLists() : [null] as $level) {
            $free = $this->openings->free($session, $level);
            if ($free !== null && $free <= 0) {
                $this->clearTold($session, $level);
            }
        }
    }

    /**
     * Clear the marks of being told of a seat open, of every place not ended on one list of a session.
     *
     * @param  Session  $session  The session, locked.
     * @param  ?PricingLevelDetails  $level  The level whose list it is; null for the session's one list.
     */
    private function clearTold(Session $session, ?PricingLevelDetails $level = null): void
    {
        foreach (SessionWaitlistEntry::query()->where('session_id', $session->id)->where('pricing_level_id', $level?->key)->whereNull('ended_at')->whereNotNull('opening_told_at')->orderBy('id')->lockForUpdate()->get() as $entry) {
            $entry->opening_told_at = null;
            $entry->save();
        }
    }

    /**
     * Clear an offer that ran out or no longer fits, and tell the place it passed; it keeps its place.
     *
     * @param  SessionWaitlistEntry  $entry  The place, locked.
     * @param  bool  $missed  Whether it counts as an offer the place let run out.
     */
    private function clearOffer(SessionWaitlistEntry $entry, bool $missed): void
    {
        $until = $entry->offer_expires_at?->format('U.u') ?? '';
        $entry->offer_expires_at = null;
        $entry->offer_shared = false;
        $entry->offer_reminded_at = null;
        if ($missed) {
            $entry->offers_missed++;
        }
        $entry->save();
        $this->jobs->dispatch(new SendWaitlistNotice(WaitlistNotices::PASSED, $entry->public_id, $until));
    }

    /**
     * End a place once, with how and by whom; an offer it held goes with it.
     *
     * @param  SessionWaitlistEntry  $entry  The place, locked.
     * @param  WaitlistEntryEnd  $as  How it ends.
     * @param  ActedBy  $by  Who ended it: a person, an integration key, or the system.
     */
    private function end(SessionWaitlistEntry $entry, WaitlistEntryEnd $as, ActedBy $by): void
    {
        $entry->ended_at = CarbonImmutable::instance($this->days->now());
        $entry->ended_as = $as;
        $entry->fill($this->keyColumns->columns($by, 'session_waitlist_entries', 'ended'));
        $entry->offer_expires_at = null;
        $entry->offer_shared = false;
        $entry->save();
        $this->log->info('A place on a waitlist ended', ['sessionWaitlistEntryId' => $entry->public_id, 'as' => $as->value]);
    }
}
