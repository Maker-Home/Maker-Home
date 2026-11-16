<?php

declare(strict_types=1);

namespace App\Services\Claims;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Claims\ClaimHeldBack;
use App\Enums\Claims\ClaimRunPeople;
use App\Enums\Claims\ClaimState;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Memberships\Standing;
use App\Enums\People\ContactPointType;
use App\Jobs\Claims\SendClaimInvitation;
use App\Models\Claims\ClaimInvitation;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\ContactPoint;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\Imports\ImportLinkColumns;
use App\Services\Memberships\MembershipDays;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Claims\ClaimRunCounts;
use App\Support\Claims\ClaimsSettings;
use App\Support\Claims\ClaimStateView;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesQueue;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * Invitations to claim a record the move brought (docs/design.md MIG-4, MIG-25, W-72): who is invited,
 * in what order, and where each person the move brought stands.
 *
 * The people the move brought are those an import source links to by a person's record that still
 * leads to them. Where one stands is derived when asked: claimed once they sign in here, by a claim or a
 * sign-in given by hand; invited while the last link sent still works; link run out once it has run out
 * or was used up without a claim; sending while the worker has not yet sent it; not invited where nobody
 * has; and held back, with the reason, where no invitation may go now. An invitation is held back from a
 * person with no email address on file, one who may not sign in, and one not seen for longer than a
 * setting, since the address may be someone else's by then: a person is seen while a membership covers
 * them in good standing, grace or pending, and was last seen on the last day a membership that
 * covered them, as its holder or through a household they had a place in, was paid for or ran.
 *
 * A run takes people in order of need: those in good standing first, then grace, pending, and
 * then the rest by who was seen last most recently, the newest first, each order kept by the record's
 * age. Of two people who share the address on file each is invited, and only the first to claim can
 * claim with it (W-72). Inviting writes the invitation and pushes the job that sends it, in the
 * caller's transaction, so a change that rolls back sends nothing; the link and its secret are made in
 * the worker ({@see send()}).
 */
final readonly class ClaimInvitations
{
    /** The best standings first: the order of need (MIG-4). */
    private const array STANDING_ORDER = [Standing::Good, Standing::Grace, Standing::Pending];

    /**
     * @param  ConnectionInterface  $database  The transaction an invitation is written in.
     * @param  Dispatcher  $jobs  Pushes the job that sends.
     * @param  SignInPagesQueue  $queue  The queue it goes on, the sign-in pages' own.
     * @param  PersonRecords  $people  The address on file.
     * @param  SignInAddresses  $signInAddresses  Whether a person signs in here.
     * @param  SignInAccounts  $accounts  Whether a person may sign in.
     * @param  MembershipStandings  $standings  Who stands where now, and when a membership was last paid for.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  SettingsReader  $settings  How long a person may go unseen.
     * @param  ImportLinkColumns  $columns  Which import links still lead to their records.
     * @param  CursorPager  $pager  Pages the list.
     * @param  LinkMessages  $messages  Makes and sends the link, in the worker.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
        private PersonRecords $people,
        private SignInAddresses $signInAddresses,
        private SignInAccounts $accounts,
        private MembershipStandings $standings,
        private MembershipDays $days,
        private SettingsReader $settings,
        private ImportLinkColumns $columns,
        private CursorPager $pager,
        private LinkMessages $messages,
        private ClockInterface $clock,
    ) {}

    /**
     * One page of where the people the move brought stand, oldest record first, of the people the caller
     * may be given alone: the rest are left out before the page is cut, so they are in no page and no count.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(Person): bool  $shown  Whether the caller may be given a person.
     * @return Page<ClaimStateView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, \Closure $shown): Page|Refusal
    {
        $shownKeys = [];
        foreach ($this->brought()->orderBy('id')->get() as $person) {
            if ($shown($person)) {
                $shownKeys[] = $person->id;
            }
        }
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Person::query()->whereKey($shownKeys)->orderBy('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        /** @var list<Person> $people */
        $people = $found->items;
        $standings = $this->standings->peopleNow($people);

        return new Page(array_map(fn (Person $person): ClaimStateView => $this->stateOf($person, $standings[$person->id] ?? null), $people), $found->nextCursor);
    }

    /**
     * Where one person stands now.
     *
     * @param  Person  $person  The person.
     */
    public function state(Person $person): ClaimStateView
    {
        return $this->stateOf($person, $this->standings->peopleNow([$person])[$person->id] ?? null);
    }

    /**
     * Whether an address is the confirmed address of a person the move brought who has not claimed their
     * record yet, ignoring case: joining online treats it as on file, so that person claims their record
     * and does not join as someone new (MEM-4, D224).
     *
     * @param  string  $address  The address typed.
     */
    public function holdsUnclaimed(string $address): bool
    {
        return $this->unclaimedHolding($address)->exists();
    }

    /**
     * The people the move brought who have not claimed their record yet and hold an address confirmed,
     * ignoring case, oldest record first: whom a sign-in link asked for that address invites to claim,
     * since none of them can sign in yet (MIG-4, SEC-16).
     *
     * @param  string  $address  The address typed.
     * @return list<Person>
     */
    public function unclaimedAt(string $address): array
    {
        return array_values(Person::query()->whereIn('id', $this->unclaimedHolding($address)->select('person_id'))->orderBy('id')->get()->all());
    }

    /**
     * Invite one person, as an admin asks: the invitation is written and the job that sends it pushed, in
     * one transaction joined to the caller's.
     *
     * @param  Person  $person  The person.
     * @return ClaimInvitation|Refusal A refusal with code `claimInvitationRefused`, as {@see refusalToInvite()} says.
     */
    public function invite(Person $person): ClaimInvitation|Refusal
    {
        $view = $this->state($person);
        $refusal = self::refusalToInvite($view);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(fn (): ClaimInvitation => $this->write($person));
    }

    /**
     * A run of invitations: the people it sends to by their state, in order of need, up to the most
     * given and never past the setting's most; on a dry run, only the counts, with nothing written.
     *
     * @param  ClaimRunPeople  $whom  Whom it sends to.
     * @param  int  $most  The most it sends.
     * @param  bool  $dryRun  Whether it only counts.
     */
    public function run(ClaimRunPeople $whom, int $most, bool $dryRun): ClaimRunCounts
    {
        $most = min($most, $this->settings->integer(ClaimsSettings::RUN_MOST));
        $people = array_values($this->brought()->orderBy('id')->get()->all());
        $standings = $this->standings->peopleNow($people);
        $taken = [];
        $heldBack = [];
        $considered = 0;
        foreach ($people as $person) {
            $standing = $standings[$person->id] ?? null;
            $view = $this->stateOf($person, $standing);
            if ($view->state === ClaimState::HeldBack && $view->heldBack !== null && $view->heldBack !== ClaimHeldBack::SignsInAlready) {
                $considered++;
                $heldBack[$view->heldBack->value] = ($heldBack[$view->heldBack->value] ?? 0) + 1;

                continue;
            }
            if (! $whom->takes($view->state)) {
                continue;
            }
            $considered++;
            $taken[] = ['person' => $person, 'rank' => self::rankOf($standing), 'seen' => $this->lastSeenDay($person, $standing) ?? ''];
        }
        usort($taken, static fn (array $a, array $b): int => [$a['rank'], $b['seen'] === '' ? 1 : 0, $b['seen'], $a['person']->id] <=> [$b['rank'], $a['seen'] === '' ? 1 : 0, $a['seen'], $b['person']->id]);
        $chosen = array_slice($taken, 0, $most);
        if (! $dryRun) {
            $this->database->transaction(function () use ($chosen): void {
                foreach ($chosen as $one) {
                    $this->write($one['person']);
                }
            });
        }
        ksort($heldBack);

        return new ClaimRunCounts($dryRun, $considered, count($chosen), count($taken) - count($chosen), $heldBack);
    }

    /**
     * Send the invitation a public id names, in the worker, as {@see send()} does; nothing for an id that
     * names none.
     *
     * @param  string  $publicId  The invitation's public id.
     */
    public function sendById(string $publicId): void
    {
        $invitation = ClaimInvitation::query()->where('public_id', $publicId)->first();
        if ($invitation !== null) {
            $this->send($invitation);
        }
    }

    /**
     * Send an invitation, in the worker: the person is checked again, the link made and sent to the
     * address on file now, and the invitation records the link, or why it was held back. An invitation
     * the worker already took is left as it is. Run outside any transaction, as the notifier asks.
     *
     * @param  ClaimInvitation  $invitation  The invitation.
     */
    public function send(ClaimInvitation $invitation): void
    {
        if ($invitation->sign_in_link_id !== null || $invitation->held_back !== null) {
            return;
        }
        $person = Person::query()->whereKey($invitation->person_id)->first();
        $heldBack = ClaimHeldBack::MayNotSignIn;
        $issued = null;
        if ($person !== null) {
            $heldBack = $this->heldBackNow($person, $this->standings->peopleNow([$person])[$person->id] ?? null);
            $address = $this->people->email($person)?->value;
            if ($heldBack === null && $address === null) {
                $heldBack = ClaimHeldBack::NoAddressOnFile;
            } elseif ($heldBack === null) {
                $issued = $this->messages->sendClaim($person, $address);
            }
        }
        $this->database->transaction(function () use ($invitation, $issued, $heldBack): void {
            $stored = ClaimInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            if ($stored->sign_in_link_id !== null || $stored->held_back !== null) {
                return;
            }
            $stored->fill($issued === null ? ['held_back' => $heldBack] : ['sign_in_link_id' => $issued->link->id]);
            $stored->save();
        });
    }

    /**
     * The refusal of an invitation an admin asks for one person; null when it may go.
     *
     * @param  ClaimStateView  $view  Where the person stands.
     * @return ?Refusal A refusal with code `claimInvitationRefused` for a person who signs in already,
     *                  holds a link that still works or has an invitation waiting, or is held back, with
     *                  words that say which and what to do.
     */
    public static function refusalToInvite(ClaimStateView $view): ?Refusal
    {
        return match ($view->state) {
            ClaimState::Claimed => new Refusal(RefusalCode::ClaimInvitationRefused, 'This person signs in already, so there is nothing to claim.', 'The person has a sign-in address.'),
            ClaimState::Invited, ClaimState::Sending => new Refusal(RefusalCode::ClaimInvitationRefused, 'This person has a link that still works, or one on its way. Wait until it runs out.', 'The person\'s last invitation is waiting or its link still works.'),
            ClaimState::HeldBack => new Refusal(RefusalCode::ClaimInvitationRefused, self::heldBackWords($view->heldBack), 'No invitation may go to the person now: '.($view->heldBack->value ?? 'held back').'.'),
            ClaimState::NotInvited, ClaimState::LinkRanOut => null,
        };
    }

    /**
     * The words that say why no invitation goes to a person, and what to do.
     *
     * @param  ?ClaimHeldBack  $reason  Why.
     */
    private static function heldBackWords(?ClaimHeldBack $reason): string
    {
        return match ($reason) {
            ClaimHeldBack::NoAddressOnFile, null => 'No email address on file can take this person\'s link. Give them a sign-in at the door, after checking a photo ID.',
            ClaimHeldBack::NotSeenRecently => 'This person has not been seen for a long time, so the address on file may be someone else\'s now. Give them a sign-in at the door, after checking a photo ID.',
            ClaimHeldBack::SignsInAlready => 'This person signs in already, so there is nothing to claim.',
            ClaimHeldBack::MayNotSignIn => 'This person may not sign in now.',
        };
    }

    /**
     * Write an invitation and push the job that sends it, inside the caller's transaction.
     *
     * @param  Person  $person  The person.
     */
    private function write(Person $person): ClaimInvitation
    {
        $invitation = new ClaimInvitation(['person_id' => $person->id, 'sign_in_link_id' => null, 'held_back' => null]);
        $invitation->save();
        $this->jobs->dispatch((new SendClaimInvitation($invitation->public_id))->onQueue($this->queue->name));

        return $invitation;
    }

    /**
     * The confirmed email points, at an address ignoring case, of people the move brought who do not sign
     * in yet.
     *
     * @param  string  $address  The address.
     * @return Builder<ContactPoint>
     */
    private function unclaimedHolding(string $address): Builder
    {
        return ContactPoint::query()->where('type', ContactPointType::Email->value)->whereNotNull('confirmed_at')
            ->whereRaw('lower(value) = lower(?)', [$address])
            ->whereIn('person_id', $this->brought()->select('id'))
            ->whereNotIn('person_id', ContactPoint::query()->where('for_sign_in', true)->select('person_id'));
    }

    /**
     * The people the move brought: linked from an import source by a person's record that still leads to
     * them, and not merged into another.
     *
     * @return Builder<Person>
     */
    private function brought(): Builder
    {
        $links = $this->columns->live(ImportLink::query())->where('type', ImportLinkType::Person->value)->whereNotNull('person_id')->select('person_id');

        return Person::query()->whereIn('id', $links)->whereNull('merged_into_person_id');
    }

    /**
     * Where one person stands, given their standing now.
     *
     * @param  Person  $person  The person.
     * @param  ?Standing  $standing  Their standing now; null for none.
     */
    private function stateOf(Person $person, ?Standing $standing): ClaimStateView
    {
        $latest = ClaimInvitation::query()->where('person_id', $person->id)->orderByDesc('id')->first();
        $link = $latest?->sign_in_link_id === null ? null : SignInLink::query()->whereKey($latest->sign_in_link_id)->first();
        $invitedAt = $latest?->created_at?->toDateTimeImmutable();
        $linkExpiresAt = $link?->expires_at->toDateTimeImmutable();
        if ($this->signInAddresses->of($person) !== null) {
            return new ClaimStateView($person, ClaimState::Claimed, null, $invitedAt, $linkExpiresAt);
        }
        if ($latest !== null && $latest->sign_in_link_id === null && $latest->held_back === null) {
            return new ClaimStateView($person, ClaimState::Sending, null, $invitedAt, null);
        }
        if ($link !== null && $link->used_at === null && $link->expires_at->greaterThan($this->now())) {
            return new ClaimStateView($person, ClaimState::Invited, null, $invitedAt, $linkExpiresAt);
        }
        $heldBack = $this->heldBackNow($person, $standing);
        if ($heldBack !== null) {
            return new ClaimStateView($person, ClaimState::HeldBack, $heldBack, $invitedAt, $linkExpiresAt);
        }

        return new ClaimStateView($person, $link === null ? ClaimState::NotInvited : ClaimState::LinkRanOut, null, $invitedAt, $linkExpiresAt);
    }

    /**
     * Why no invitation may go to a person now; null when one may.
     *
     * @param  Person  $person  The person.
     * @param  ?Standing  $standing  Their standing now; null for none.
     */
    private function heldBackNow(Person $person, ?Standing $standing): ?ClaimHeldBack
    {
        if ($this->signInAddresses->of($person) !== null) {
            return ClaimHeldBack::SignsInAlready;
        }
        if ($this->accounts->byKey($person->id) === null) {
            return ClaimHeldBack::MayNotSignIn;
        }
        if ($this->people->email($person) === null) {
            return ClaimHeldBack::NoAddressOnFile;
        }
        $seen = $this->lastSeenDay($person, $standing);
        $since = CarbonImmutable::parse($this->days->today())->subDays($this->settings->integer(ClaimsSettings::NOT_SEEN_DAYS))->format('Y-m-d');

        return $seen === null || $seen < $since ? ClaimHeldBack::NotSeenRecently : null;
    }

    /**
     * The last day a person was seen: today while a membership covers them in good standing, grace or
     * pending; otherwise the last day a membership that covered them was paid for or ran, as its
     * holder or through a household they had a place in; null for never.
     *
     * @param  Person  $person  The person.
     * @param  ?Standing  $standing  Their standing now; null for none.
     */
    private function lastSeenDay(Person $person, ?Standing $standing): ?string
    {
        if ($standing !== null && in_array($standing, self::STANDING_ORDER, true)) {
            return $this->days->today();
        }
        $households = HouseholdMember::query()->where('person_id', $person->id)->pluck('household_id')->all();
        $memberships = Membership::query()->where(static function (Builder $query) use ($person, $households): void {
            $query->where('person_id', $person->id)->orWhereIn('household_id', $households);
        })->get()->all();
        $last = null;
        foreach ($this->standings->factsOf(array_values($memberships)) as $facts) {
            $day = $facts->paidThrough() ?? $facts->endsOn;
            if ($day !== null && ($last === null || $day > $last)) {
                $last = $day;
            }
        }

        return $last;
    }

    /**
     * Where a standing comes in the order of need: lower first.
     *
     * @param  ?Standing  $standing  The standing; null for none.
     */
    private static function rankOf(?Standing $standing): int
    {
        $rank = array_search($standing, self::STANDING_ORDER, true);

        return is_int($rank) ? $rank : count(self::STANDING_ORDER);
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
