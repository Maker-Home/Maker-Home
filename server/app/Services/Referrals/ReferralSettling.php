<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\Memberships\FreeMonths;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Referrals\ReferralRewardType;
use App\Enums\Referrals\ReferralSettlement;
use App\Jobs\Referrals\SendReferralRewardNotice;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipCoverage;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Memberships\PersonStatus;
use App\Support\Referrals\ReferralSettings;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Settling referrals (docs/design.md REF-3, REF-4, P7): the one writer of a referral's settlement, which the
 * daily job asks. It reads the referrals not settled that were made within the window, the longer of
 * {@see ReferralSettings::MONTHS_IN_ROW} months of 31 days and {@see ReferralSettings::ANNUAL_DAYS} days, each
 * with 31 days more; one older is never read again. Where each stands is worked out once for them all
 * ({@see ReferralStatusService}), so a run reads them in a fixed number of statements however many there are, and
 * only one that has qualified costs more. It settles whatever {@see ReferralSettings::ON} says now: a
 * referral recorded was promised.
 *
 * Each qualified referral is settled in a transaction of its own. It takes the referral's row `FOR UPDATE`
 * first, then whatever the giver of the reward takes: the membership's row for free months, the payer's
 * ledger lock for credit. One settled already is left as it is, so a run twice, or two runs at once, settle
 * it once. Unless {@see ReferralSettings::WITHIN_HOUSEHOLD} is true, a referrer of the household of the person
 * referred, or covered by one membership with them, settles `samePlan`. Otherwise the reward is given, once
 * for the referral by its source record, and the settlement is written in the same transaction:
 * - free months, to the membership that covers the referrer now and renews, through the one door the system
 *   gives them by ({@see FreeMonths::grant()}); none such, or a refusal `notRenewing` or `membershipEnded`,
 *   settles `referrerNotRenewing`;
 * - credit, to the referrer, only while they are in good standing or grace now ({@see Ledger::giveCredit()});
 *   otherwise it settles `referrerNotMember`. It is ordinary credit from then on.
 * Nothing is ever owed for a referral. A refusal the rules above do not name settles nothing and is tried
 * again on the next run. A referral that settles `rewarded` pushes the notice to the referrer, while it is
 * enabled. One referral's fault is logged at error, naming it, and the run goes on to the next.
 */
final readonly class ReferralSettling
{
    /** The reason a reward is given for, written for the member. */
    public const string REASON = 'Referral reward';

    /** The days added to each window, and the days of a month in it. */
    private const int MONTH_DAYS = 31;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each settling. Its default connection is asked at each call.
     * @param  ReferralStatusService  $standing  Which referrals have qualified.
     * @param  SettingsReader  $settings  The window, the reward, and whether one household may refer itself.
     * @param  MembershipStatuses  $standings  Where the referrer stands now, and the memberships that cover them.
     * @param  HouseholdRepository  $households  The household each person is in.
     * @param  MembershipCoverage  $coverage  Whether a membership covers a person.
     * @param  FreeMonths  $freeMonths  Gives free months.
     * @param  Ledger  $ledger  Gives credit.
     * @param  LedgerReader  $ledgerReader  The organization's currency.
     * @param  MembershipDays  $days  The moment now.
     * @param  Dispatcher  $jobs  Pushes the notice.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ReferralStatusService $standing,
        private SettingsReader $settings,
        private MembershipStatuses $standings,
        private HouseholdRepository $households,
        private MembershipCoverage $coverage,
        private FreeMonths $freeMonths,
        private Ledger $ledger,
        private LedgerReader $ledgerReader,
        private MembershipDays $days,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Settle every referral within the window that has qualified.
     *
     * @return int How many this run settled.
     */
    public function settleDue(): int
    {
        $window = max($this->settings->integer(ReferralSettings::MONTHS_IN_ROW) * self::MONTH_DAYS + self::MONTH_DAYS, $this->settings->integer(ReferralSettings::ANNUAL_DAYS) + self::MONTH_DAYS);
        $from = $this->days->now()->modify("-{$window} days");
        /** @var list<Referral> $referrals */
        $referrals = array_values(Referral::query()->whereNull('settled_at')->where('created_at', '>=', $from->format('Y-m-d H:i:s.uP'))->orderBy('id')->get()->all());
        $standings = $this->standing->of($referrals);
        $settled = 0;
        foreach ($referrals as $referral) {
            if (! $standings[$referral->id]->qualified) {
                continue;
            }
            try {
                $settled += $this->settle($referral) ? 1 : 0;
            } catch (\Throwable $failure) {
                $this->log->error('A referral could not be settled; it is tried again on the next run', ['referralId' => $referral->public_id, 'failure' => $failure::class.': '.$failure->getMessage()]);
            }
        }

        return $settled;
    }

    /**
     * Settle one qualified referral, in a transaction of its own.
     *
     * @param  Referral  $referral  The referral.
     * @return bool Whether this call settled it: false for one settled already, or a reward refused for a reason that settles nothing.
     */
    private function settle(Referral $referral): bool
    {
        return $this->connections->connection()->transaction(function () use ($referral): bool {
            $stored = Referral::query()->whereKey($referral->id)->lockForUpdate()->first();
            if ($stored === null || $stored->isSettled()) {
                return false;
            }
            $referrer = Person::query()->whereKey($stored->referrer_person_id)->firstOrFail();
            $referred = Person::query()->whereKey($stored->referred_person_id)->firstOrFail();
            $standing = $this->standings->getStatusNow($referrer);
            $settlement = ! $this->settings->boolean(ReferralSettings::WITHIN_HOUSEHOLD) && $this->shareHousehold($stored, $referrer, $referred, $standing)
                ? ReferralSettlement::SamePlan
                : $this->reward($stored, $referrer, $standing);
            if ($settlement === null) {
                return false;
            }
            $stored->fill(['settled_at' => $this->days->now(), 'settlement' => $settlement]);
            $stored->save();
            $this->log->info('A referral was settled', ['referralId' => $stored->public_id, 'settlement' => $settlement->value]);
            if ($settlement === ReferralSettlement::Rewarded && $this->settings->boolean(ReferralSettings::REWARD_NOTICES_ENABLED)) {
                $this->jobs->dispatch(new SendReferralRewardNotice($stored->public_id));
            }

            return true;
        });
    }

    /**
     * Give the referral's reward, as the setting says now, and say how it settles.
     *
     * @param  Referral  $referral  The referral, under its lock.
     * @param  Person  $referrer  The referring member.
     * @param  PersonStatus  $standing  Where they stand now.
     * @return ?ReferralSettlement How it settles; null where a giver refused for a reason that settles nothing.
     */
    private function reward(Referral $referral, Person $referrer, PersonStatus $standing): ?ReferralSettlement
    {
        $source = ReferralStatusService::sourceRecordOf($referral);
        if (ReferralRewardType::tryFrom($this->settings->text(ReferralSettings::REWARD)) === ReferralRewardType::Credit) {
            if (! ($standing->standing?->isMember() ?? false)) {
                return ReferralSettlement::ReferrerNotMember;
            }
            $amount = new Money($this->settings->integer(ReferralSettings::CREDIT_AMOUNT), $this->ledgerReader->currency());
            $credit = $this->ledger->giveCredit($referrer, $amount, self::REASON, $source);
            if ($credit instanceof Refusal) {
                $this->log->error('The credit of a referral was refused; it is tried again on the next run', ['referralId' => $referral->public_id, 'code' => $credit->code->value]);

                return null;
            }

            return ReferralSettlement::Rewarded;
        }
        $membership = $this->renewingMembership($standing);
        if ($membership === null) {
            return ReferralSettlement::ReferrerNotRenewing;
        }
        $grant = $this->freeMonths->grant($membership, $this->settings->integer(ReferralSettings::FREE_MONTHS), self::REASON, ActedBy::system(), $source);
        if (! $grant instanceof Refusal) {
            return ReferralSettlement::Rewarded;
        }
        if ($grant->code === RefusalCode::NotRenewing || $grant->code === RefusalCode::MembershipEnded) {
            return ReferralSettlement::ReferrerNotRenewing;
        }
        $this->log->error('The free months of a referral were refused; it is tried again on the next run', ['referralId' => $referral->public_id, 'code' => $grant->code->value]);

        return null;
    }

    /**
     * The membership that covers the referrer now and renews: in good standing or grace for them, neither
     * sponsored nor canceled. The first by row key where several do.
     *
     * @param  PersonStatus  $standing  Where the referrer stands now.
     */
    private function renewingMembership(PersonStatus $standing): ?Membership
    {
        foreach ($standing->covering as ['membership' => $membership, 'standing' => $its]) {
            if ($its->isMember() && ! $membership->isSponsored() && $membership->canceled_at === null) {
                return $membership;
            }
        }

        return null;
    }

    /**
     * Whether the referrer and the person referred are of one household, or one membership covers both now:
     * the referral's own, or one that covers the referrer.
     *
     * @param  Referral  $referral  The referral.
     * @param  Person  $referrer  The referring member.
     * @param  Person  $referred  The person referred.
     * @param  PersonStatus  $standing  Where the referrer stands now, with the memberships that cover them.
     */
    private function shareHousehold(Referral $referral, Person $referrer, Person $referred, PersonStatus $standing): bool
    {
        $household = $this->households->findForPerson($referred);
        if ($household !== null && $household->id === $this->households->findForPerson($referrer)?->id) {
            return true;
        }
        $own = Membership::query()->whereKey($referral->membership_id)->first();
        if ($own !== null && $this->coverage->covers($own, $referrer->id)) {
            return true;
        }
        foreach ($standing->covering as ['membership' => $membership]) {
            if ($this->coverage->covers($membership, $referred->id)) {
                return true;
            }
        }

        return false;
    }
}
