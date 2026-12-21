<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notices of a membership canceled and kept (docs/design.md MEM-9, PAY-28, MSG-2, MEM-24): to every adult on
 * the plan, its payer always and each other person on it known to be 18 or older, a membership canceled, with
 * its last day and that nothing more is charged; one canceled while its first term waited for a program, which has
 * ended at once and whose first term's payment goes back; and a cancellation taken back, so that it renews again. Each
 * is sent by a job pushed in the transaction that caused it, so a change rolled back tells nobody, and checks
 * when it is sent that its reason still holds: a cancellation taken back since tells nothing of it, and one
 * made again since tells nothing of the keeping. Neither may be switched off, since each is about the
 * person's own money and access (NTF-3). The notifier sends nothing twice for one cause, and each
 * cancellation is a cause of its own, named by the moment it was made.
 */
final readonly class MembershipNotices
{
    /** A membership canceled. */
    public const string CANCELED = 'membership.canceled';

    /** A membership canceled while its first term waited for a program: it has ended, and the payment goes back (MEM-24). */
    public const string CANCELED_BEFORE_START = 'membership.canceledBeforeStart';

    /** A cancellation taken back: the membership is kept. */
    public const string REACTIVATED = 'membership.reactivated';

    /** How the moment a cancellation was made is written, in the job and in the cause. */
    public const string MOMENT_FORMAT = 'Y-m-d\TH:i:s.uP';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'plan' => 'Sample Plan', 'endsOn' => 'the last day'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  HouseholdRepository  $households  The people on a household's plan, and its payer.
     * @param  PersonAges  $ages  Who of them is known to be an adult.
     * @param  MembershipStatusService  $statuses  The membership's last day.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  MembershipPlans  $plans  The plan the membership is on today.
     */
    public function __construct(
        private Notifier $notifier,
        private HouseholdRepository $households,
        private PersonAges $ages,
        private MembershipStatusService $statuses,
        private MembershipDays $days,
        private SettingsReader $settings,
        private MembershipPlans $plans,
    ) {}

    /**
     * The notices, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::CANCELED, 'Your membership with {organization} is canceled',
                'Hello {name}. The {plan} membership with {organization} is canceled. It ends after {endsOn}, and nothing more is charged for it. To keep it, choose Keep membership on the membership page before then.'),
            self::entry(self::CANCELED_BEFORE_START, 'Your membership with {organization} is canceled',
                'Hello {name}. The {plan} membership with {organization} is canceled, and it has ended, since its first term had not started. What was paid for it goes back to the way it was paid, and what can\'t go back that way is added to the payer\'s credit.'),
            self::entry(self::REACTIVATED, 'Your membership with {organization} is kept',
                'Hello {name}. The {plan} membership with {organization} is no longer canceled. It renews as before.'),
        ];
    }

    /**
     * Send one notice about a membership to every adult on its plan, where its reason still holds.
     *
     * @param  string  $key  One of the keys.
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $canceledAt  The moment the cancellation it is about was made, in {@see MOMENT_FORMAT}.
     * @return bool Whether it was handed to the notifier: false for a membership gone, and for one that no
     *              longer stands as the notice says.
     *
     * @throws \LogicException For a key that is not one of them, or a transaction open.
     */
    public function send(string $key, string $membershipId, string $canceledAt): bool
    {
        if (! in_array($key, [self::CANCELED, self::CANCELED_BEFORE_START, self::REACTIVATED], true)) {
            throw new \LogicException("The memberships send no notice {$key}.");
        }
        $membership = Membership::query()->where('public_id', $membershipId)->first();
        if ($membership === null) {
            return false;
        }
        $now = $membership->canceled_at?->format(self::MOMENT_FORMAT);
        if ($key === self::REACTIVATED ? $now !== null : $now !== $canceledAt) {
            return false;
        }
        $plan = $this->plans->now($membership);
        $parameters = [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'plan' => $plan->name,
            'endsOn' => $this->statuses->getDetailsByMembership([$membership])[$membership->id]->lastDay() ?? '',
        ];
        $origin = $key.'.'.$membershipId.'.'.$canceledAt;
        foreach ($this->adultsOn($membership) as $person) {
            $this->notifier->send($key, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, ...$parameters]), $origin);
        }

        return true;
    }

    /**
     * Every adult on a membership's plan today: its payer, and each other person on it known to be 18 or
     * older. A membership of one person is its holder's, who is told where they pay for it or are an adult.
     *
     * @param  Membership  $membership  The membership.
     * @return list<Person>
     */
    public function adultsOn(Membership $membership): array
    {
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payer = $household === null ? Person::query()->whereKey($membership->payer_person_id)->first() : $this->households->getPayer($household);
        $people = $household === null ? Person::query()->whereKey($membership->person_id)->get()->all() : $this->households->getPeopleOnDate($household, $this->days->today());
        $told = $payer === null ? [] : [$payer->id => $payer];
        foreach ($people as $person) {
            if (! array_key_exists($person->id, $told) && $this->ages->isKnownAdult($person)) {
                $told[$person->id] = $person;
            }
        }

        return array_values($told);
    }

    /**
     * One notice to a person on the plan, by email or a direct chat message.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function entry(string $key, string $subject, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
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
        );
    }
}
