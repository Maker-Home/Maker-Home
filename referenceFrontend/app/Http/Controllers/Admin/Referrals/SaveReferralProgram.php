<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Referrals;

use App\ApiClient\ApiClient;
use App\ApiClient\ReferralRewardType;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/referrals/program`: Save of the form of the referral program (docs/design.md REF-1, REF-2,
 * OPS-9, setSetting), each a setting of its own sent only where it was chosen or typed otherwise than the form
 * was drawn with, with that setting's version tag, each asking a reauthentication as every setting does. Free
 * months that are not a whole number, or credit that is not an amount of the organization's currency, are
 * refused beside the field with nothing sent; the range is the server's to say. A refusal with nothing saved
 * comes back to the form in the server's words; one after the first was saved says so. Saved, it redraws the
 * card Referral program.
 */
final readonly class SaveReferralProgram
{
    /** The form's name on its page. */
    public const string FORM = 'referralProgram';

    /** The fields, each by the setting it sets. */
    public const array FIELDS = [
        ReferralProgram::ON => 'on',
        ReferralProgram::REWARD => 'reward',
        ReferralProgram::FREE_MONTHS => 'freeMonths',
        ReferralProgram::CREDIT_AMOUNT => 'creditAmount',
    ];

    /** The value of On in the field `on`; anything else is Off. */
    public const string ON = 'on';

    /** The value of Off in the field `on`. */
    public const string OFF = 'off';

    /** The prefix of the hidden fields of the values as the form drew them. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The Referrals page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  RefusalsForPeople  $refusals  A refusal after the first was saved, as a person reads it.
     * @param  OrganizationTime  $organization  The currency the credit is in.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
    ) {}

    /**
     * The hidden field of a setting's value as the form drew it.
     *
     * @param  string  $field  The field.
     */
    public static function drawn(string $field): string
    {
        return self::DRAWN.ucfirst($field);
    }

    /**
     * Send what changed.
     *
     * @param  Request  $request  The form, with each field, the values it was drawn with and each setting's tag.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $form = $this->urls->route('admin.referrals.program');
        if ($this->access->knownNotPermitted('setSetting')) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        $typed = [];
        $faults = [];
        foreach (self::FIELDS as $setting => $field) {
            $text = trim(FormInput::text($request, $field));
            if ($text === trim(FormInput::text($request, self::drawn($field)))) {
                continue;
            }
            $value = match ($setting) {
                ReferralProgram::ON => $text === self::ON,
                ReferralProgram::REWARD => ReferralRewardType::tryFrom($text)?->value,
                ReferralProgram::FREE_MONTHS => FormInput::wholeNumberOf($text),
                default => $this->credit($text),
            };
            if ($value === null) {
                $faults[$field] = match ($setting) {
                    ReferralProgram::REWARD => 'Choose free months or credit.',
                    ReferralProgram::FREE_MONTHS => 'Enter a whole number of months.',
                    default => 'Enter an amount, such as 25.00.',
                };

                continue;
            }
            $typed[$setting] = $value;
        }
        if ($faults !== []) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was saved. Check the fields marked.', $faults), self::FORM, $form);
        }
        if ($typed === []) {
            return $this->outcome->done($request, $this->urls->route('admin.referrals'), 'Nothing changed');
        }
        $saved = 0;
        foreach ($typed as $setting => $value) {
            $etag = RecordTags::sent($request, $setting);
            if ($etag === null) {
                return $this->outcome->untagged($request, 'setSetting', self::FORM, $form);
            }
            $set = $this->api->setSetting($setting, new SetSettingRequest($value), $etag);
            if ($set instanceof Refusal) {
                return $saved === 0
                    ? $this->outcome->refused($request, $set, 'setSetting', self::FORM, $form, ['settingKey' => $setting])
                    : $this->outcome->partlyDone($request, $this->refusals->forPerson($set, 'setSetting'), self::FORM, $form, SeveralCallSave::OTHERS_SAVED, false);
            }
            $saved++;
        }

        return $this->outcome->shown($request, $this->urls->route('admin.referrals'), ListReferrals::PROGRAM);
    }

    /**
     * The credit typed, in minor units of the organization's currency; null where it is not an amount of it,
     * or the currency cannot be read.
     *
     * @param  string  $text  What was typed.
     */
    private function credit(string $text): ?int
    {
        $currency = $this->organization->currency();

        return is_string($currency) ? MoneyAmount::minorUnits($text, $currency) : null;
    }
}
