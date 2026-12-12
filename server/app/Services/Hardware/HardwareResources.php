<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\Access\AccessUnlocks;
use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Calendar\CalendarMeeting;
use App\Http\Resources\Hardware\Hardware as HardwareResource;
use App\Http\Resources\Hardware\HardwareCheckInWindow;
use App\Http\Resources\Hardware\HardwareKeySummary;
use App\Http\Resources\Hardware\HardwarePointedAt;
use App\Http\Resources\Hardware\HardwareReleaseNotTaken;
use App\Http\Resources\Hardware\HardwareReleaseOrder;
use App\Http\Resources\Hardware\HardwareSession;
use App\Http\Resources\Hardware\HardwareUnlock;
use App\Http\Resources\Hardware\HardwareWebhookSubscription;
use App\Http\Resources\Reference;
use App\Models\Access\ToolSession;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Models\Hooks\WebhookSubscription;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Services\Access\ToolSessions;
use App\Services\Events\EarlyStarts;
use App\Services\Events\EventDays;
use App\Services\Events\EventRules;
use App\Services\HardwareReleases\HardwareReleaseOrders;
use App\Services\Hooks\HardwareSubscriptions;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\PersonMentions;
use App\Support\Access\AccessUnlock;
use App\Support\Access\HandUnlock;
use App\Support\Access\UnlockQuestion;
use App\Support\Api\Caller;
use App\Support\Areas\AreaChain;
use App\Support\HardwareReleases\ReleaseOrder;
use Illuminate\Database\Eloquent\Collection;
use Psr\Clock\ClockInterface;

/**
 * The answers for hardware (docs/design.md D38, INT-14, SEC-10, R129): the one place a piece's answer is
 * put together for a caller, each fact read once for all the pieces of an answer, so a page of them costs
 * the same few statements as one, its location and the areas above it among them, however deep they sit. What its keys say of it is {@see HardwareService::getDetails()}'s.
 *
 * The class a check-in tablet reaches now is worked out at each answer ({@see PointedEvents}), and costs
 * no statement for a page of pieces none of which is pointed at one. The tablet's own read of itself
 * ({@see self::own()}) is also given the class's meetings and when check-in opens and closes at the one on
 * now or next, which its screen checks people in by, a private class's included, since that class is the
 * one its key reaches; no other answer is given them.
 *
 * The open tool session each piece's working key opened is read for every piece of an answer in one
 * statement, and in none where no piece has a working key, naming nobody (ACC-9, HW-7): by its own read a
 * reader that restarted learns the session it holds.
 *
 * Whether the door or the tool each piece is located at is kept unlocked by itself now, for an event or by
 * an admin's unlock of the piece, and until when, is the one decider's second question, asked once for
 * every piece of an answer at the answer's moment ({@see AccessDecision::unlockedAmong()}), so a page costs
 * two statements more; a piece located nowhere is answered locked. The event named is given to a caller who
 * may read it. An admin's unlock that holds is given with who made it, under the rule of who added the
 * piece. Each piece's own subscription is given with when it last had a delivery taken, in two statements
 * for the page, while the piece holds a working key. The piece's own read is given the answer its state read worked out,
 * which wrote the access record's entry, and does not ask again, so the answer and the entry agree. A key
 * that does not hold the access check, which writes no entry, is told of no unlock of the piece it is tied
 * to, on its own read and on its read of the hardware alike, so only a key that writes the entry is ever
 * told to hold a latch; a person's read, and a key's read of another piece, still show it.
 *
 * The release each piece is ordered to run is read for every piece of an answer in one statement, and in
 * none where no piece keeps an order; whether that order stands, or ended not taken, is
 * {@see ReleaseOrder}'s one rule, asked with the version the piece last stated (HW-15). An order not taken
 * is given with the last fault of the update kept with it. What each piece last reported of its health is
 * read for every piece of an answer in one statement ({@see HardwareHealth::of()}).
 *
 * Two fields name another record, and each is given only to a caller who may be given that record,
 * and is otherwise null, as for none: its key, to a caller who may see integration keys, and who added
 * it, to a caller who may see that piece of hardware and that person's name, whole or not at all. So the hardware
 * reading itself is given neither.
 *
 * A piece's secret settings are given as their text on its own read with its own key alone ({@see self::own()}),
 * and as true where set to every other caller, the key's read of its own piece by readHardware included (HW-17).
 */
final readonly class HardwareResources
{
    /**
     * @param  HardwareService  $hardware  What its keys say of each piece.
     * @param  Authorizer  $permissions  Whether the caller may see keys, and hardware.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  ClockInterface  $clock  The moment of the answer.
     * @param  IntegrationKeyService  $keys  The integration key that added a piece, where a key did.
     * @param  PointedEvents  $pointed  The event each check-in tablet reaches now.
     * @param  EventRules  $rules  The title of each event a tablet reaches.
     * @param  EarlyStarts  $early  From when a check-in at a meeting is taken.
     * @param  EventDays  $days  The day a meeting starts on where the organization is.
     * @param  ToolSessions  $sessions  The open tool session each piece's working key opened.
     * @param  AccessDecision  $decision  Whether the door each piece stands at is kept unlocked by itself now.
     * @param  HardwareReleaseOrders  $orders  The release each piece's order names.
     * @param  HardwareHealth  $health  What each piece last reported of its health.
     * @param  HardwareSubscriptions  $subscriptions  Each piece's own subscription.
     * @param  WebhookDeliveries  $deliveries  When each piece's subscription last had a delivery taken.
     * @param  AccessUnlocks  $events  The event each place is kept unlocked for, to a caller who may read it.
     * @param  HardwareSecretSettings  $secrets  The text of a piece's secret settings, for its own read alone.
     */
    public function __construct(
        private HardwareService $hardware,
        private Authorizer $permissions,
        private PersonMentions $mentions,
        private ClockInterface $clock,
        private IntegrationKeyService $keys,
        private PointedEvents $pointed,
        private EventRules $rules,
        private EarlyStarts $early,
        private EventDays $days,
        private ToolSessions $sessions,
        private AccessDecision $decision,
        private HardwareReleaseOrders $orders,
        private HardwareHealth $health,
        private HardwareSubscriptions $subscriptions,
        private WebhookDeliveries $deliveries,
        private AccessUnlocks $events,
        private HardwareSecretSettings $secrets,
    ) {}

    /**
     * The answer for one piece.
     *
     * @param  Hardware  $hardware  The piece, saved.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Hardware $hardware, Caller $caller): HardwareResource
    {
        return $this->of([$hardware], $caller)[0];
    }

    /**
     * The answer for a piece as it reads itself with its own key: as {@see self::one()} gives it, and, while
     * it reaches a class, with that class's meetings and when check-in opens and closes at the one on now or
     * next; and with whether its door is kept unlocked as its state read worked it out, not asked again.
     *
     * @param  Hardware  $hardware  The piece the calling key stands for, saved.
     * @param  Caller  $caller  The piece's own key.
     * @param  ?AccessUnlock  $unlock  Until when its door is kept unlocked, as the state read worked it out; null while it is locked.
     */
    public function own(Hardware $hardware, Caller $caller, ?AccessUnlock $unlock): HardwareResource
    {
        return $this->of([$hardware], $caller, true, $unlock)[0];
    }

    /**
     * The answers for some pieces, in their order.
     *
     * @param  list<Hardware>  $hardware  The pieces, saved.
     * @param  Caller  $caller  Who is asking.
     * @param  bool  $own  Whether it is the one piece reading itself with its own key.
     * @param  ?AccessUnlock  $ownUnlock  For the piece reading itself, until when its door is kept unlocked, as its state read worked it out; null while it is locked, and for any other answer.
     * @return list<HardwareResource>
     */
    public function of(array $hardware, Caller $caller, bool $own = false, ?AccessUnlock $ownUnlock = null): array
    {
        $details = $this->hardware->getDetails($hardware);
        (new Collection($hardware))->load(['tool.area', 'area']);
        $starts = [];
        foreach ($hardware as $piece) {
            $start = $piece->limitArea();
            if ($start !== null) {
                $starts[] = $start;
            }
        }
        $above = Area::above($starts);
        $chains = [];
        foreach ($hardware as $piece) {
            $start = $piece->limitArea();
            $chains[$piece->id] = $start === null ? new AreaChain([]) : AreaChain::of($start, $above);
            if ($start !== null) {
                $piece->knowChain($chains[$piece->id]);
            }
        }
        $seesKeys = $this->permissions->checkAllRecords($caller, Permission::SystemIntegrationKeyView) === true;
        $seesAll = $this->permissions->checkAllRecords($caller, Permission::AccessHardwareView) === true;
        $seesAdder = [];
        foreach ($hardware as $piece) {
            $seesAdder[$piece->id] = $seesAll || $this->permissions->checkRecord($caller, Permission::AccessHardwareView, $piece) === true;
        }
        $adders = [];
        $ids = array_values(array_unique(array_filter(array_map(static fn (Hardware $piece): ?int => $seesAdder[$piece->id] ? $piece->added_by_person_id : null, $hardware), static fn (?int $id): bool => $id !== null)));
        foreach ($ids === [] ? [] : Person::query()->whereKey($ids)->get() as $person) {
            $adders[$person->id] = $person;
        }
        $keyIds = $this->keys->referencesOf(array_map(static fn (Hardware $piece): ?int => $seesAdder[$piece->id] ? $piece->added_by_integration_key_id : null, $hardware));
        $shown = $this->mentions->givenTo($caller);
        $reached = $this->pointed->reachedBy($hardware);
        $events = [];
        foreach ($reached as $event) {
            $events[$event->id] = $event;
        }
        $rules = $events === [] ? [] : $this->rules->of(array_values($events));
        $now = $this->clock->now();
        $workingKeys = [];
        foreach ($details as $pieceDetails) {
            if ($pieceDetails->workingKey !== null) {
                $workingKeys[] = $pieceDetails->workingKey->id;
            }
        }
        $sessions = $this->sessions->openOfKeys($workingKeys, $now);
        $unlocks = $own ? [$ownUnlock] : $this->withoutOwnUnlock($this->unlocksOf($hardware, $chains, $now), $hardware, $caller);
        foreach (array_keys($hardware) as $index) {
            $unlocks[$index] ??= null;
        }
        $releases = $this->orders->releasesOf($hardware);
        $reports = $this->health->of($hardware);
        $subscriptions = $this->subscriptions->of($hardware);
        $delivered = $this->deliveries->lastDeliveredAt(array_values(array_map(static fn (WebhookSubscription $subscription): int => $subscription->id, $subscriptions)));
        $eventKeys = [];
        foreach ($unlocks as $unlock) {
            if ($unlock?->eventKey !== null) {
                $eventKeys[] = $unlock->eventKey;
            }
        }
        $unlockedFor = $this->events->listSummaries($eventKeys, $caller);
        $starters = [];
        $starterIds = array_values(array_unique(array_filter(array_map(static fn (Hardware $piece): ?int => $seesAdder[$piece->id] ? $piece->unlock_started_by_person_id : null, $hardware), static fn (?int $id): bool => $id !== null)));
        foreach ($starterIds === [] ? [] : Person::query()->whereKey($starterIds)->get() as $person) {
            $starters[$person->id] = $person;
        }
        $starterKeyIds = $this->keys->referencesOf(array_map(static fn (Hardware $piece): ?int => $seesAdder[$piece->id] ? $piece->unlock_started_by_integration_key_id : null, $hardware));
        $resources = [];
        foreach ($hardware as $index => $piece) {
            $pieceDetails = $details[$piece->id];
            $release = $piece->release_id === null ? null : $releases[$piece->release_id] ?? null;
            $stated = $pieceDetails->seen?->clientVersion;
            $adder = $piece->added_by_person_id === null || ! $seesAdder[$piece->id] ? null : $adders[$piece->added_by_person_id] ?? null;
            $resources[] = HardwareResource::of(
                $piece,
                $chains[$piece->id],
                $pieceDetails,
                $seesKeys && $pieceDetails->workingKey !== null ? HardwareKeySummary::of($pieceDetails->workingKey) : null,
                $adder !== null && $shown($adder) ? Reference::of($adder) : null,
                $piece->added_by_integration_key_id === null || ! $seesAdder[$piece->id] ? null : ($keyIds[$piece->added_by_integration_key_id] ?? null),
                isset($reached[$piece->id]) ? $this->pointedAt($reached[$piece->id], $rules[$reached[$piece->id]->id]->title, $own) : null,
                self::session($pieceDetails->workingKey === null ? null : $sessions[$pieceDetails->workingKey->id] ?? null),
                $unlocks[$index]?->until,
                ReleaseOrder::stands($piece, $release, $stated, $now) ? self::order($piece, $release) : null,
                ReleaseOrder::notTaken($piece, $release, $stated, $now) && $release !== null && $piece->release_ordered_at !== null ? new HardwareReleaseNotTaken($release->version, $piece->release_ordered_at, $piece->release_fault) : null,
                $reports[$piece->id] ?? null,
                self::handUnlock($piece, $now, $seesAdder[$piece->id] ? $starters[$piece->unlock_started_by_person_id ?? 0] ?? null : null, $shown, $starterKeyIds[$piece->unlock_started_by_integration_key_id ?? 0] ?? null),
                $unlocks[$index]?->eventKey === null ? null : $unlockedFor[$unlocks[$index]->eventKey] ?? null,
                self::subscription($pieceDetails->workingKey === null ? null : $subscriptions[$piece->id] ?? null, $delivered),
                $own ? $this->secrets->ownValues($piece) : null,
            );
        }

        return $resources;
    }

    /**
     * The unlocks of some pieces, less that of the piece the calling key is tied to where that key does not
     * hold the access check, so a key that writes no unlock entry is never told to hold a latch. Read only
     * where some piece is unlocked and the caller is a key.
     *
     * @param  array<int, ?AccessUnlock>  $unlocks  By the piece's place in the list; null while it is locked.
     * @param  list<Hardware>  $hardware  The pieces.
     * @param  Caller  $caller  Who is asking.
     * @return array<int, ?AccessUnlock> The same, by the piece's place in the list.
     */
    private function withoutOwnUnlock(array $unlocks, array $hardware, Caller $caller): array
    {
        if ($caller->integrationKeyId === null || array_filter($unlocks) === []) {
            return $unlocks;
        }
        $standing = $this->keys->getKeyAndStatus($caller->integrationKeyId);
        if ($standing === null || $standing[0]->hardware_id === null || in_array(Permission::AccessAccessCheck, $standing[1]->granted, true)) {
            return $unlocks;
        }
        foreach ($hardware as $index => $piece) {
            if ($piece->id === $standing[0]->hardware_id) {
                $unlocks[$index] = null;
            }
        }

        return $unlocks;
    }

    /**
     * Whether the door or the tool each piece is located at is kept unlocked by itself at a moment, for an
     * event or by an admin's unlock of that piece, asked of the one decider once for all of them; a piece
     * located nowhere is not asked about and is locked.
     *
     * @param  list<Hardware>  $hardware  The pieces, their tools and areas read.
     * @param  array<int, AreaChain>  $chains  Each piece's area and every area above it, by its row key.
     * @param  \DateTimeInterface  $now  The answer's moment.
     * @return array<int, ?AccessUnlock> By the piece's place in the list; null while it is locked.
     */
    private function unlocksOf(array $hardware, array $chains, \DateTimeInterface $now): array
    {
        $at = \DateTimeImmutable::createFromInterface($now);
        $questions = [];
        foreach ($hardware as $index => $piece) {
            $place = match (true) {
                $piece->tool_id !== null => $piece->tool,
                $piece->area_id !== null => $piece->area,
                default => null,
            };
            if ($place !== null) {
                $questions[$index] = UnlockQuestion::atPlace($place, $chains[$piece->id], $at, HandUnlock::of($piece, $at));
            }
        }
        if ($questions === []) {
            return [];
        }
        $resources = $this->decision->unlockedAmong(array_values($questions));
        $unlocks = [];
        foreach (array_keys($questions) as $asked => $index) {
            $unlocks[$index] = $resources[$asked];
        }

        return $unlocks;
    }

    /**
     * The answer for an admin's unlock of a piece that holds now; null for none.
     *
     * @param  Hardware  $piece  The piece.
     * @param  \DateTimeInterface  $now  The answer's moment.
     * @param  ?Person  $starter  Who made it, where the caller may see who; null otherwise.
     * @param  \Closure(Person): bool  $shown  Whether the caller is given a mention of a person.
     * @param  ?Reference  $starterKey  The key that made it, where the caller may see who; null otherwise.
     */
    private static function handUnlock(Hardware $piece, \DateTimeInterface $now, ?Person $starter, \Closure $shown, ?Reference $starterKey): ?HardwareUnlock
    {
        $hand = HandUnlock::of($piece, $now);
        if ($hand === null) {
            return null;
        }

        return new HardwareUnlock($hand->endsAt, $hand->startedAt, $starter !== null && $shown($starter) ? Reference::of($starter) : null, $starterKey);
    }

    /**
     * The answer for a piece's own subscription; null for none.
     *
     * @param  ?WebhookSubscription  $subscription  The subscription, where the piece holds a working key.
     * @param  array<int, \DateTimeImmutable>  $delivered  When each subscription last had a delivery taken, by row key.
     */
    private static function subscription(?WebhookSubscription $subscription, array $delivered): ?HardwareWebhookSubscription
    {
        return $subscription === null ? null : new HardwareWebhookSubscription($subscription->publicId(), $subscription->address, $delivered[$subscription->id] ?? null);
    }

    /**
     * The answer for the order a piece keeps; null where it keeps none.
     *
     * @param  Hardware  $piece  The piece.
     * @param  ?HardwareRelease  $release  The release its order names.
     */
    private static function order(Hardware $piece, ?HardwareRelease $release): ?HardwareReleaseOrder
    {
        return $release === null || $piece->release_ordered_at === null ? null : new HardwareReleaseOrder($release->version, $piece->release_ordered_at);
    }

    /**
     * The answer for the open tool session a piece's working key opened, naming nobody; null for none.
     *
     * @param  ?ToolSession  $session  The session; null for none.
     */
    private static function session(?ToolSession $session): ?HardwareSession
    {
        return $session === null ? null : new HardwareSession($session->publicId(), $session->started_at, $session->ends_by);
    }

    /**
     * The answer for the class a tablet reaches: its id and title, and for the tablet's own read its
     * meetings and when check-in opens and closes at the one on now or next. That one is the meeting whose
     * check-in is open now, the latest of them where two are open at once; where none is open, the first
     * whose end, and the time after it that access lasts, has not passed. Inside the window there always
     * is one.
     *
     * @param  Event  $event  The class it reaches now.
     * @param  string  $title  Its title as people read it.
     * @param  bool  $own  Whether the tablet reads itself.
     */
    private function pointedAt(Event $event, string $title, bool $own): HardwarePointedAt
    {
        if (! $own) {
            return new HardwarePointedAt($event->publicId(), $title);
        }
        $meetings = array_values(EventMeeting::query()->where('event_id', $event->id)->orderBy('starts_at')->orderBy('id')->get()->all());
        $now = $this->days->now();
        $window = null;
        foreach ($meetings as $meeting) {
            $closes = \DateTimeImmutable::createFromInterface($meeting->ends_at)->modify('+'.$event->access_ends_after_seconds.' seconds');
            if ($closes <= $now) {
                continue;
            }
            $opens = $this->early->takenFrom($meeting);
            if ($opens > $now) {
                $window ??= new HardwareCheckInWindow($meeting->publicId(), $opens, $closes);
                break;
            }
            $window = new HardwareCheckInWindow($meeting->publicId(), $opens, $closes);
        }

        return new HardwarePointedAt(
            $event->publicId(),
            $title,
            array_map(fn (EventMeeting $meeting): CalendarMeeting => new CalendarMeeting($meeting->publicId(), $meeting->starts_at, $meeting->ends_at, $this->days->dayOf($meeting->starts_at)), $meetings),
            $window,
        );
    }
}
