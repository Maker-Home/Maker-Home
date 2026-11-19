<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\Households;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notice of a change of plan whose charge did not go through (docs/design.md MEM-7, PAY-40, MSG-2): to
 * the payer, saying why, and that the plan has not changed and nothing is owed for it. It is sent by a job
 * pushed in the transaction that marked the change failed, so a change rolled back tells nobody, and checks
 * when it is sent that the change still stands as failed. It may not be switched off, since it is about the
 * person's own money (NTF-3). The notifier sends nothing twice for one change.
 */
final readonly class PlanChangeNotices
{
    /** A change of plan whose charge failed or was dropped. */
    public const string FAILED = 'membership.planChangeFailed';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'fromPlan' => 'Sample Plan', 'toPlan' => 'Larger Sample Plan', 'reason' => 'The card was declined.'];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  Households  $households  Who pays for a household.
     * @param  SettingsReader  $settings  The organization's name.
     */
    public function __construct(
        private Notifier $notifier,
        private Households $households,
        private SettingsReader $settings,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = 'Your plan with {organization} has not changed';
        $body = 'Hello {name}. The payment to change your membership with {organization} from {fromPlan} to {toPlan} did not go through. {reason} Your plan has not changed, and nothing is owed for it.';
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return [new NotificationEntry(
            key: self::FAILED,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            typedParameters: ['name' => 'there'],
        )];
    }

    /**
     * Send the notice of a change whose charge did not go through, where the change still stands as failed.
     *
     * @param  string  $key  The notice's key, {@see FAILED}.
     * @param  string  $planChangeId  The change's public id.
     * @return bool Whether it was handed to the notifier.
     *
     * @throws \LogicException For another key.
     */
    public function send(string $key, string $planChangeId): bool
    {
        if ($key !== self::FAILED) {
            throw new \LogicException("The changes of plan send no notice {$key}.");
        }
        $change = MembershipPlanChange::query()->where('public_id', $planChangeId)->first();
        if ($change === null || $change->state !== PlanChangeState::Failed) {
            return false;
        }
        $membership = Membership::query()->whereKey($change->membership_id)->firstOrFail();
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payer = $household instanceof Household ? $this->households->payer($household) : Person::query()->whereKey($membership->payer_person_id)->firstOrFail();
        $charge = $change->charge_id === null ? null : Charge::query()->whereKey($change->charge_id)->first();
        $this->notifier->send($key, new NotificationTarget(Recipient::person($payer), [
            'name' => $payer->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'fromPlan' => Plan::query()->whereKey($change->from_plan_id)->firstOrFail()->name,
            'toPlan' => Plan::query()->whereKey($change->to_plan_id)->firstOrFail()->name,
            'reason' => self::reason($charge),
        ]), $key.'.'.$planChangeId);

        return true;
    }

    /**
     * Why the charge did not go through, in plain words.
     *
     * @param  ?Charge  $charge  The charge.
     */
    public static function reason(?Charge $charge): string
    {
        if ($charge === null || $charge->state === PaymentsChargeState::Dropped) {
            return 'The payment could not be sent to the card in time.';
        }

        return match ($charge->failure_reason) {
            PaymentFailureReason::TryAgainLater => 'The card was declined this time. You can try again later.',
            PaymentFailureReason::PayerMustAct => 'The card was declined. Check it with your bank, or save another card.',
            PaymentFailureReason::CompanyFault => 'The payment company could not take the payment. You can try again later.',
            PaymentFailureReason::NeverWorks, null => 'The card was declined. Save another card to try again.',
        };
    }
}
