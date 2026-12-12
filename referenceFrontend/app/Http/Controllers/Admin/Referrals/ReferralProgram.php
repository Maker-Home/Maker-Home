<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Referrals;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\ReferralRewardType;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Roles\UnreadableResponse;
use App\Support\Api\ShownRefusal;
use Illuminate\Container\Attributes\Scoped;

/**
 * The referral program (docs/design.md REF-1, REF-2, OPS-9): the settings `referralsOn`, `referralReward`,
 * `referralFreeMonths` and `referralCreditAmount`, read together (readSetting) where the person may read the
 * settings. The Referrals page's card Referral program and its form draw them. For a person who may not read
 * the settings nothing is asked, and the card says so.
 *
 * It is bound for the request, and asking it twice asks once.
 */
#[Scoped]
final class ReferralProgram
{
    /** Whether referrals are offered. */
    public const string ON = 'referralsOn';

    /** Which reward a referral gives: free months or credit. */
    public const string REWARD = 'referralReward';

    /** How many free months a referral gives. */
    public const string FREE_MONTHS = 'referralFreeMonths';

    /** How much credit a referral gives, in minor units of the organization's currency. */
    public const string CREDIT_AMOUNT = 'referralCreditAmount';

    /** The settings, in the order the card and the form draw them. */
    public const array KEYS = [self::ON, self::REWARD, self::FREE_MONTHS, self::CREDIT_AMOUNT];

    /** @var array<string, PendingCall<Setting>> Each setting asked, by its key; empty until asked, or where the person may not read them. */
    private array $asked = [];

    /** Whether the reads have been asked in this request. */
    private bool $askedOnce = false;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the person may read the settings.
     * @param  RefusalsForPeople  $refusals  A refused read, as a person reads it.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Ask for the four settings in the request's pool, once, where the person may read them.
     */
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        if ($this->access->mayCall('readSetting')) {
            foreach (self::KEYS as $key) {
                $this->asked[$key] = $this->pool->readSetting($key);
            }
        }
    }

    /**
     * The four settings by their key, or the first refused read fit to show; null where the person may not
     * read the settings.
     *
     * @return array<string, Setting>|ShownRefusal|null
     */
    public function settings(): array|ShownRefusal|null
    {
        $this->ask();
        if ($this->asked === []) {
            return null;
        }
        $settings = [];
        foreach ($this->asked as $key => $asked) {
            try {
                $answer = $asked->answer();
            } catch (UnexpectedAnswer $failure) {
                $answer = UnreadableResponse::of($failure);
            }
            if ($answer instanceof Refusal) {
                return $this->refusals->forPerson($answer, 'readSetting');
            }
            $settings[$key] = $answer;
        }

        return $settings;
    }

    /**
     * Whether referrals are offered, as the setting stands.
     *
     * @param  array<string, Setting>  $settings  The settings as read.
     */
    public static function on(array $settings): bool
    {
        return ($settings[self::ON] ?? null)?->value === true;
    }

    /**
     * The reward chosen, as the setting stands: free months where it holds nothing this frontend knows.
     *
     * @param  array<string, Setting>  $settings  The settings as read.
     */
    public static function reward(array $settings): ReferralRewardType
    {
        $value = ($settings[self::REWARD] ?? null)?->value;

        return is_string($value) ? (ReferralRewardType::tryFrom($value) ?? ReferralRewardType::FreeMonths) : ReferralRewardType::FreeMonths;
    }

    /**
     * A whole number a setting holds; null where it holds none.
     *
     * @param  array<string, Setting>  $settings  The settings as read.
     * @param  string  $key  The setting.
     */
    public static function number(array $settings, string $key): ?int
    {
        $value = ($settings[$key] ?? null)?->value;

        return is_int($value) ? $value : null;
    }
}
