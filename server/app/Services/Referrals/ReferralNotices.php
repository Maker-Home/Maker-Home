<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\Referrals\ReferralRewardType;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\Referrals\ReferralReward;
use App\Support\Referrals\ReferralSettings;
use App\Support\System\SystemSettings;

/**
 * The notice of a referral's reward (docs/design.md REF-4, NTF-3, MSG-2): to the referring member, once,
 * saying what they were given, with a link to their referrals on the portal. It never names the person
 * referred. It is sent by a job pushed in the transaction that settled the referral, so a settling rolled
 * back tells nobody. It is about the person's own money, so they may not switch it off; it is new and sent
 * by the system by itself, so it is sent only while {@see ReferralSettings::REWARD_NOTICES_ENABLED} is true,
 * which is asked when the job is pushed and again when it is sent. The notifier sends nothing twice for one
 * referral.
 */
final readonly class ReferralNotices
{
    /** A referral gave the referring member its reward. */
    public const string REWARDED = 'referral.rewarded';

    /** The path of the portal's referrals on the frontend. */
    public const string REFERRALS_PATH = FrontendPaths::PORTAL_REFERRALS;

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'reward' => '1 free month', 'referralsLink' => 'https://example.org/portal/referrals'];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  SettingsReader  $settings  Whether it is enabled and the organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  ReferralStatusService  $status  The reward the referral gave.
     */
    public function __construct(
        private Notifier $notifier,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private ReferralStatusService $status,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Your referral earned a reward';
        $body = 'Hello {name}. A person you referred has stayed, so you have been given {reward}. See your referrals: {referralsLink}';
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return [new NotificationEntry(
            key: self::REWARDED,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::MembershipAndAccount,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
        )];
    }

    /**
     * The reward in words, as the notice gives it: "1 free month", "{n} free months" or the credit's amount.
     *
     * @param  ReferralReward  $reward  The reward.
     */
    public static function rewardWords(ReferralReward $reward): string
    {
        if ($reward->type === ReferralRewardType::Credit && $reward->amount !== null) {
            return LedgerAmounts::words($reward->amount);
        }
        $months = $reward->months ?? 1;

        return $months === 1 ? '1 free month' : "{$months} free months";
    }

    /**
     * Tell the referring member of a referral's reward, where it gave one and the notice is enabled.
     *
     * @param  string  $referralId  The referral's public id.
     * @return bool Whether it was handed to the notifier: false for a referral gone, one with no reward, or while the notice is off.
     */
    public function send(string $referralId): bool
    {
        if (! $this->settings->boolean(ReferralSettings::REWARD_NOTICES_ENABLED)) {
            return false;
        }
        $referral = Referral::query()->where('public_id', $referralId)->first();
        if ($referral === null) {
            return false;
        }
        $reward = $this->status->of([$referral])[$referral->id]->reward;
        $referrer = Person::query()->whereKey($referral->referrer_person_id)->first();
        if ($reward === null || $referrer === null) {
            return false;
        }
        $this->notifier->send(self::REWARDED, new NotificationTarget(Recipient::person($referrer), [
            'name' => $referrer->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'reward' => self::rewardWords($reward),
            'referralsLink' => FrontendLinks::of($this->frontendHome)->to(self::REFERRALS_PATH),
        ]), self::REWARDED.'.'.$referralId);

        return true;
    }
}
