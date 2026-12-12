<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Broadcasts\Broadcast;
use App\Models\Certifications\Certification;
use App\Models\MailingLists\MailingList;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRepository;
use App\Support\ActedBy;
use App\Support\Broadcasts\BroadcastLongVersion;
use App\Support\Broadcasts\BroadcastWriting;
use App\Support\MailingLists\MailingListChange;
use App\Support\MailingLists\MailingListWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;

/**
 * A chapter of the sample set: mailing lists and broadcasts to look at (docs/design.md MSG-3, MSG-4). Four
 * computed lists, the members, the holders of the laser cutter, the instructors and the holders of the
 * front desk's role; two subscribed lists open to the public, each with a dozen addresses that confirmed
 * their sign-up; one list retired; one still in the import source's charge, as the import brings a list
 * kept in the old system; and three broadcasts, every one a draft. The samples have no chat transport, so no
 * broadcast posts to a chat channel. No send is ordered and no sign-up's email is sent, so loading the
 * samples sends nothing, now or later. Each list and each broadcast is found by its name, so a second load
 * makes nothing.
 */
final readonly class MailingListSamples implements SampleChapter
{
    /** The domain of every sample address, which no mail is ever delivered to. */
    private const string DOMAIN = 'example.test';

    /** How many confirmed addresses each subscribed list has. */
    private const int SUBSCRIBERS = 12;

    /** The certification whose holders the computed list of holders follows, by its name. */
    private const string LASER = 'Laser cutter';

    /** The starting role whose holders the list of the front desk follows, by its key. */
    private const string FRONT_DESK = 'frontDesk';

    /**
     * The subscribed lists, by name: what each is for, and the start of each of its addresses.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array SUBSCRIBED = [
        'Newsletter' => ['What is new at the space each month: classes, open nights and projects.', 'reader'],
        'Class announcements' => ['A note when new classes are on the calendar.', 'learner'],
    ];

    /** The list retired, by name. */
    private const string RETIRED = 'Old announcements';

    /** The list still in the import source's charge, by name. */
    private const string IMPORTED = 'Imported announcements';

    /**
     * @param  MailingListRepository  $lists  Makes and retires the lists.
     * @param  ListSubscriptions  $subscriptions  Records each address's sign-up and confirms it.
     * @param  BroadcastRepository  $broadcasts  Makes the drafts.
     */
    public function __construct(
        private MailingListRepository $lists,
        private ListSubscriptions $subscriptions,
        private BroadcastRepository $broadcasts,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'mailingLists';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'mailing lists of both types and broadcasts, every one a draft';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Make each list and each broadcast that is not there, and confirm the sign-ups of the subscribed lists
     * made now.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $made = 0;
        $lists = [];
        $laser = (new Certification)->newQuery()->where('name', self::LASER)->whereNull('retired_at')->orderBy('id')->first();
        $frontDesk = $context->roles[self::FRONT_DESK] ?? null;
        $computed = [
            'Members' => new PeopleSetChoice(PeopleSetKey::GoodStandingOrGrace),
            'Laser cutter holders' => $laser === null ? null : new PeopleSetChoice(PeopleSetKey::CertificationHolders, $laser->public_id),
            'Instructors' => new PeopleSetChoice(PeopleSetKey::Instructors),
            'Front desk' => $frontDesk === null ? null : new PeopleSetChoice(PeopleSetKey::RoleHolders, $frontDesk->public_id),
        ];
        foreach ($computed as $name => $set) {
            if ($set !== null) {
                [$lists[$name], $new] = $this->list(new MailingListWriting($name, '', MailingListType::Computed, $set, false));
                $made += $new;
            }
        }
        foreach (self::SUBSCRIBED as $name => [$description, $start]) {
            [$lists[$name], $new] = $this->list(new MailingListWriting($name, $description, MailingListType::Subscribed, null, true));
            $made += $new;
            if ($new === 1) {
                $made += $this->confirmed($lists[$name], $start);
            }
        }
        [$retired, $new] = $this->list(new MailingListWriting(self::RETIRED, 'The announcements before the newsletter.', MailingListType::Subscribed, null, false));
        if ($retired->retired_at === null) {
            self::accepted($this->lists->change($retired, new MailingListChange(retire: true)));
        }
        $made += $new;
        [, $new] = $this->list(new MailingListWriting(self::IMPORTED, 'Brought from the old system and still kept there.', MailingListType::Subscribed, null, true), true);
        $made += $new;

        return $made + $this->broadcastsMade($context, $lists);
    }

    /**
     * The drafts, each made where none of its name is there: one by email, one by email and text, and one
     * with only its long version written. The samples have no chat transport, so none posts to a chat
     * channel.
     *
     * @param  SampleContext  $context  The load, whose admin makes them.
     * @param  array<string, MailingList>  $lists  The lists, by name.
     */
    private function broadcastsMade(SampleContext $context, array $lists): int
    {
        $members = $lists['Members'] ?? null;
        $newsletter = $lists['Newsletter'] ?? null;
        $classes = $lists['Class announcements'] ?? null;
        if ($members === null || $newsletter === null || $classes === null) {
            return 0;
        }
        $drafts = [
            'Monthly newsletter' => [new BroadcastLongVersion('This month at the space', "Open nights are every Tuesday and Thursday.\n\nThe wood shop has a new dust collector."), null, [BroadcastChannel::Email], [$newsletter]],
            'Workshop closed Saturday' => [new BroadcastLongVersion('The workshop is closed on Saturday', 'The workshop is closed all day Saturday for the floor to be sealed. It opens again on Sunday morning.'), 'The workshop is closed Saturday for floor work. Open again Sunday.', [BroadcastChannel::Email, BroadcastChannel::Text], [$members]],
            'New classes on the calendar' => [new BroadcastLongVersion('New classes on the calendar', 'Welding, the lathe and the laser cutter all have new classes. Register on the calendar.'), 'New classes are on the calendar.', [BroadcastChannel::Email], [$classes]],
        ];
        $there = array_flip(array_map(strval(...), (new Broadcast)->newQuery()->whereIn('name', array_keys($drafts))->pluck('name')->all()));
        $made = 0;
        foreach ($drafts as $name => [$long, $short, $channels, $to]) {
            if (isset($there[$name])) {
                continue;
            }
            self::accepted($this->broadcasts->create(new BroadcastWriting($name, $long, $short, $channels, array_map(static fn (MailingList $list): string => $list->public_id, $to), []), ActedBy::person($context->admin())));
            $made++;
        }

        return $made;
    }

    /**
     * A list by its name, made where none of that name is there.
     *
     * @param  MailingListWriting  $writing  The list.
     * @param  bool  $inSourceCharge  Whether it is made as the import brings a list, in the source's charge.
     * @return array{0: MailingList, 1: int} The list, and 1 where it was made now.
     */
    private function list(MailingListWriting $writing, bool $inSourceCharge = false): array
    {
        $there = (new MailingList)->newQuery()->where('name', $writing->name)->orderBy('id')->first();
        if ($there !== null) {
            return [$there, 0];
        }

        return [self::accepted($inSourceCharge ? $this->lists->createInSourceCharge($writing) : $this->lists->create($writing)), 1];
    }

    /**
     * Sign up a dozen addresses to a subscribed list and confirm each, as each owner confirms from the email
     * a sign-up sends; the email itself is not sent.
     *
     * @param  MailingList  $list  The list.
     * @param  string  $start  The start of each address.
     */
    private function confirmed(MailingList $list, string $start): int
    {
        foreach (range(1, self::SUBSCRIBERS) as $number) {
            $address = $this->subscriptions->address($start.$number.'@'.self::DOMAIN);
            self::accepted($this->subscriptions->confirm($this->subscriptions->request($list, $address)));
        }

        return self::SUBSCRIBERS;
    }

    /**
     * What a service answered, where it did not refuse.
     *
     * @template TAnswer
     *
     * @param  TAnswer|Refusal  $result  The answer.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(mixed $result): mixed
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample was refused: {$result->devMessage}");
        }

        return $result;
    }
}
