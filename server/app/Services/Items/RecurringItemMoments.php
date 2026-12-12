<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Items\RecurringItemState;
use App\Enums\WorkingTable;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\Sequences;
use App\Support\Items\RecurringItemSettings;
use App\Support\Items\RecurringItemView;
use App\Support\Memberships\MembershipDetails;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The moments of holdings of extra items that a day brings (docs/design.md SVC-5, SVC-6, SVC-8), each
 * announced once, each by the holding's own state and nothing of a membership (SVC-5): a holding that will
 * expire within the days a setting gives and will not renew, because its ending was asked for, announced
 * as expiring and told to its holder; one whose grace has passed, announced as expired and told to its
 * holder; and one with no unit that ended as its member asked, announced as ended. A holding with a unit is announced as ended when its unit is found empty.
 *
 * A holding with a unit that stands expired or ended, its unit not yet found empty, is to be cleared (SVC-15):
 * that moment is claimed once for its last paid day, the claim is given a public id, and in the same
 * transaction the sequence `item.unitToClear` is started about that claim, anchored to the moment its
 * clear-by day begins. The claim is the record of one clearing, so a holding renewed and later to be
 * cleared again is a new claim and a new sequence.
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

    /** A holding with a unit that stands expired or ended, its unit to be cleared. */
    private const string TO_CLEAR = 'toClear';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each moment is announced in. Its default connection is asked at each call.
     * @param  RecurringItemReader  $reader  The holdings read whole.
     * @param  WorkingStore  $store  Which moments were announced.
     * @param  HookAnnouncer  $hooks  Announces each.
     * @param  Dispatcher  $jobs  Pushes each notice.
     * @param  SettingsReader  $settings  How many days ahead a holding is expiring.
     * @param  MembershipDays  $days  The moment now.
     * @param  Sequences  $sequences  Starts the sequence that tells a holder to clear a unit.
     * @param  PublicIdGenerator  $ids  The id a claim of a unit to clear is given.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RecurringItemReader $reader,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private MembershipDays $days,
        private Sequences $sequences,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Announce what a day brings.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     * @return int How many moments were announced in this run.
     */
    public function announce(string $day): int
    {
        $ahead = MembershipDetails::addDays($day, max(0, $this->settings->integer(RecurringItemSettings::EXPIRING_NOTICE_DAYS)));
        $announced = 0;
        $query = RecurringItem::query()->whereNull('undone_at')->whereNotIn('id', UnitRelease::query()->select('recurring_item_id'))->orderBy('id');
        foreach ($query->get()->chunk(200) as $chunk) {
            /** @var list<RecurringItem> $holdings */
            $holdings = array_values($chunk->all());
            foreach ($this->reader->views($holdings) as $view) {
                foreach ($this->momentsOf($view, $day, $ahead) as $moment) {
                    if ($this->announceOnce($view, $moment, $day)) {
                        $announced++;
                    }
                }
            }
        }

        return $announced;
    }

    /**
     * The claim of a unit to be cleared, by the public id it was given: the holding's row key and the last
     * paid day it was claimed for; null for an id no such claim has.
     *
     * @param  string  $publicId  The claim's public id.
     * @return ?array{recurringItemKey: int, paidThrough: ?string}
     */
    public function toClearClaim(string $publicId): ?array
    {
        $row = $this->store->table(WorkingTable::ItemAnnouncements)->where('public_id', $publicId)->where('moment', self::TO_CLEAR)->first(['recurring_item_id', 'paid_through']);
        if ($row === null) {
            return null;
        }
        $row = (array) $row;

        return ['recurringItemKey' => (int) $row['recurring_item_id'], 'paidThrough' => is_string($row['paid_through']) ? $row['paid_through'] : null];
    }

    /**
     * The moments a holding is at on a day.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $day  The day.
     * @param  string  $ahead  The last day a last paid day makes a holding expiring.
     * @return list<string>
     */
    private function momentsOf(RecurringItemView $view, string $day, string $ahead): array
    {
        $paidThrough = $view->details->paidThrough;
        $state = $view->stateOn($day);
        $moment = match ($state) {
            RecurringItemState::Active => $paidThrough !== null && $paidThrough <= $ahead && $view->details->endingAsked ? self::EXPIRING : null,
            RecurringItemState::Expired => self::EXPIRED,
            RecurringItemState::Ended => $view->unit === null && $view->details->endingAsked ? self::ENDED : null,
            RecurringItemState::Grace => null,
        };
        $moments = $moment === null ? [] : [$moment];
        if ($view->unit !== null && $view->details->clearBy($day) !== null) {
            $moments[] = self::TO_CLEAR;
        }

        return $moments;
    }

    /**
     * Claim a moment and announce it, once.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $moment  The moment.
     * @param  string  $day  The day it is announced for.
     * @return bool Whether it was announced now; false where it was before.
     */
    private function announceOnce(RecurringItemView $view, string $moment, string $day): bool
    {
        return $this->connections->connection()->transaction(function () use ($view, $moment, $day): bool {
            $claimId = $moment === self::TO_CLEAR ? $this->ids->next() : null;
            $claimed = $this->store->statement(
                WorkingTable::ItemAnnouncements,
                'INSERT INTO item_announcements (recurring_item_id, moment, paid_through, announced_at, public_id) VALUES (?, ?, ?, ?, ?) ON CONFLICT DO NOTHING',
                [$view->holding->id, $moment, $view->details->paidThrough, $this->days->now()->format('Y-m-d H:i:s.uP'), $claimId?->value],
            );
            if ($claimed === 0) {
                return false;
            }
            if ($claimId instanceof PublicId) {
                $clearBy = $view->details->clearBy($day) ?? throw new \LogicException('A unit to be cleared has a clear-by day.');
                $this->sequences->start(RecurringItemNotices::UNIT_TO_CLEAR, $claimId, $this->days->startOf($clearBy));

                return true;
            }
            $about = ['recurringItemId' => $view->holding->public_id, 'itemId' => $view->item->public_id, 'personId' => $view->holder->public_id, 'paidThrough' => $view->details->paidThrough, 'donation' => $view->item->donation];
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
