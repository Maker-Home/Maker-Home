<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notice of free months given to a membership (docs/design.md PAY-73, MSG-2): to its payer, once, saying
 * how many, why, and that each covers a renewal. It is sent by a job pushed in the transaction of an admin's
 * giving, so a giving rolled back tells nobody, and checks when it is sent that the grant still stands: one
 * taken back since tells nothing. It may not be switched off, since it is about the person's own money
 * (NTF-3). The notifier sends nothing twice for one grant.
 */
final readonly class FreeMonthNotices
{
    /** Free months given to a membership. */
    public const string GIVEN = 'membership.freeMonthsGiven';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'plan' => 'Sample Plan', 'freeMonths' => '2 free months', 'reason' => 'Thank you for helping at the open house.'];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  HouseholdRepository  $households  Who pays for a household.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  MembershipPlans  $plans  The plan the membership is on today.
     */
    public function __construct(
        private Notifier $notifier,
        private HouseholdRepository $households,
        private SettingsReader $settings,
        private MembershipPlans $plans,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Free months for your membership with {organization}';
        $body = 'Hello {name}. Your {plan} membership with {organization} was given {freeMonths}. {reason} Each free month covers one renewal, so nothing is charged for it.';
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return [new NotificationEntry(
            key: self::GIVEN,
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
     * Tell the payer of a grant's membership of it, where the grant still stands.
     *
     * @param  string  $grantId  The grant's public id.
     * @return bool Whether it was handed to the notifier: false for a grant gone or taken back.
     */
    public function send(string $grantId): bool
    {
        $grant = FreeMonthGrant::query()->where('public_id', $grantId)->first();
        if ($grant === null || $grant->isTakenBack()) {
            return false;
        }
        $membership = Membership::query()->whereKey($grant->membership_id)->firstOrFail();
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payer = $household instanceof Household ? $this->households->getPayer($household) : Person::query()->whereKey($membership->payer_person_id)->firstOrFail();
        $reason = $grant->reason;
        $this->notifier->send(self::GIVEN, new NotificationTarget(Recipient::person($payer), [
            'name' => $payer->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'plan' => $this->plans->now($membership)->name,
            'freeMonths' => $grant->months === 1 ? '1 free month' : "{$grant->months} free months",
            'reason' => preg_match('/[.!?]$/u', $reason) === 1 ? $reason : $reason.'.',
        ]), self::GIVEN.'.'.$grantId);

        return true;
    }
}
