<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\Standing;
use App\Enums\WorkingTable;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Support\Items\RecurringItemSettings;
use App\Support\Items\RecurringItemView;
use App\Support\Memberships\MembershipFacts;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * The moments of holdings of extra items that a day brings (docs/design.md SVC-5, SVC-6, SVC-8), each
 * announced once: a holding that will expire within the days a setting gives and will not renew, because
 * its ending was asked for or its holder's membership has lapsed or ended, announced as expiring and told
 * to its holder; one whose grace has passed, announced as expired and told to its holder; and one with no unit that ended as its member asked,
 * announced as ended. A holding with a unit is announced as ended when its unit is found empty.
 *
 * Which moment of which holding was announced, for which last paid day, is working state, kept in
 * `item_announcements`: claimed in the transaction that announces it, so a run started twice, or by
 * hand, announces each once, and a holding that renews and later expires again is announced again.
 */
final readonly class RecurringItemMoments
{
    /** A holding that will expire soon and will not renew. */
    private const string EXPIRING = 'expiring';

    /** A holding whose grace has passed. */
    private const string EXPIRED = 'expired';

    /** A holding with no unit that ended as its member asked. */
    private const string ENDED = 'ended';

    /**
     * @param  ConnectionInterface  $database  The transaction each moment is announced in.
     * @param  RecurringItemReader  $reader  The holdings read whole.
     * @param  MembershipStandings  $standings  Whether a holder's membership has lapsed or ended.
     * @param  WorkingStore  $store  Which moments were announced.
     * @param  HookAnnouncer  $hooks  Announces each.
     * @param  Dispatcher  $jobs  Pushes each notice.
     * @param  SettingsReader  $settings  How many days ahead a holding is expiring.
     * @param  MembershipDays  $days  The moment now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private RecurringItemReader $reader,
        private MembershipStandings $standings,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private MembershipDays $days,
    ) {}

    /**
     * Announce what a day brings.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     * @return int How many moments were announced in this run.
     */
    public function announce(string $day): int
    {
        $ahead = MembershipFacts::addDays($day, max(0, $this->settings->integer(RecurringItemSettings::EXPIRING_NOTICE_DAYS)));
        $announced = 0;
        $query = RecurringItem::query()->whereNull('undone_at')->whereNotIn('id', UnitRelease::query()->select('recurring_item_id'))->orderBy('id');
        foreach ($query->get()->chunk(200) as $chunk) {
            /** @var list<RecurringItem> $holdings */
            $holdings = array_values($chunk->all());
            foreach ($this->reader->views($holdings) as $view) {
                $moment = $this->momentOf($view, $day, $ahead);
                if ($moment !== null && $this->announceOnce($view, $moment)) {
                    $announced++;
                }
            }
        }

        return $announced;
    }

    /**
     * The moment a holding is at on a day; null for none.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $day  The day.
     * @param  string  $ahead  The last day a last paid day makes a holding expiring.
     */
    private function momentOf(RecurringItemView $view, string $day, string $ahead): ?string
    {
        $paidThrough = $view->facts->paidThrough;

        return match ($view->stateOn($day)) {
            RecurringItemState::Active => $paidThrough !== null && $paidThrough <= $ahead && $this->willNotRenew($view, $day) ? self::EXPIRING : null,
            RecurringItemState::Expired => self::EXPIRED,
            RecurringItemState::Ended => $view->unit === null && $view->facts->endingAsked ? self::ENDED : null,
            RecurringItemState::Grace => null,
        };
    }

    /**
     * Whether a holding will not renew: its ending was asked for, or its holder's membership has lapsed or
     * ended, or no membership covers them, unless anyone may take its item (SVC-5).
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $day  The day.
     */
    private function willNotRenew(RecurringItemView $view, string $day): bool
    {
        if ($view->facts->endingAsked) {
            return true;
        }
        if (! $view->tiedToMembership()) {
            return false;
        }
        $standing = $this->standings->personOn($view->holder, $day)->standing;

        return $standing === null || $standing === Standing::Lapsed || $standing === Standing::Ended;
    }

    /**
     * Claim a moment and announce it, once.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $moment  The moment.
     * @return bool Whether it was announced now; false where it was before.
     */
    private function announceOnce(RecurringItemView $view, string $moment): bool
    {
        return $this->database->transaction(function () use ($view, $moment): bool {
            $claimed = $this->store->statement(
                WorkingTable::ItemAnnouncements,
                'INSERT INTO item_announcements (recurring_item_id, moment, paid_through, announced_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                [$view->holding->id, $moment, $view->facts->paidThrough, $this->days->now()->format('Y-m-d H:i:s.uP')],
            );
            if ($claimed === 0) {
                return false;
            }
            $about = ['recurringItemId' => $view->holding->public_id, 'itemId' => $view->item->public_id, 'personId' => $view->holder->public_id, 'paidThrough' => $view->facts->paidThrough, 'donation' => $view->item->donation];
            $this->hooks->announce(match ($moment) {
                self::EXPIRING => HookName::RecurringItemExpiring,
                self::EXPIRED => HookName::RecurringItemExpired,
                default => HookName::RecurringItemEnded,
            }, $about);
            if ($moment === self::EXPIRING) {
                $this->jobs->dispatch(new SendRecurringItemNotice(RecurringItemNotices::EXPIRING, $view->holding->public_id));
            }
            // A donation that expires holds nothing to clear out, so neither its donor nor an admin is told (PAY-18).
            if ($moment === self::EXPIRED && ! $view->item->donation) {
                $this->jobs->dispatch(new SendRecurringItemNotice(RecurringItemNotices::EXPIRED, $view->holding->public_id));
            }

            return true;
        });
    }
}
