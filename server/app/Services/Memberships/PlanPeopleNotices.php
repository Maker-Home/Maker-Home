<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Notifications\Notifier;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notices of a plan's other people (docs/design.md MEM-2, D271, MSG-2, SEC-14): the invitation, sent to
 * the address invited with its link; its answer, accepted or declined, told to the payer; and a person's
 * taking off, told to that person. The invitation goes to an address nobody has proven yet, so it carries
 * nothing a person typed, not even the name the payer gave: the page its link opens shows who invited them.
 * Each is sent by a job pushed in the transaction that caused it, and checks when it is sent that its reason
 * still holds: an invitation answered, canceled or sent again since is not sent. None may be switched off,
 * since each is about a place on a membership. The notifier sends nothing twice for one cause.
 */
final readonly class PlanPeopleNotices
{
    /** An invitation to take a place on a plan, to the address invited. */
    public const string INVITED = 'membership.invited';

    /** An invitation accepted, to the payer. */
    public const string ACCEPTED = 'membership.invitationAccepted';

    /** An invitation declined, to the payer. */
    public const string DECLINED = 'membership.invitationDeclined';

    /** A person taken off a plan, to that person. */
    public const string REMOVED = 'membership.personRemoved';

    /** How a moment is written in a cause. */
    public const string MOMENT_FORMAT = 'Y-m-d\TH:i:s.uP';

    /** The four keys. */
    private const array KEYS = [self::INVITED, self::ACCEPTED, self::DECLINED, self::REMOVED];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = [
        'name' => 'Sample Person',
        'person' => 'Sample Person',
        'organization' => 'Organization name',
        'plan' => 'Sample Plan',
        'until' => 'Friday 3 May',
        'link' => 'https://members.example.org/membership-invitation?link=sample',
    ];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  MembershipInvitationLinks  $links  Makes an invitation's link.
     * @param  PlanPeopleReader  $reader  Whether an invitation still waits.
     * @param  MembershipPlans  $plans  The plan a membership is on today.
     * @param  MembershipDays  $days  The day an invitation runs out on.
     * @param  SettingsReader  $settings  The organization's name.
     */
    public function __construct(
        private Notifier $notifier,
        private MembershipInvitationLinks $links,
        private PlanPeopleReader $reader,
        private MembershipPlans $plans,
        private MembershipDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * The four, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::INVITED, [Channel::Email], 'You are invited to a membership with {organization}',
                'You are invited to take a place on a {plan} membership with {organization}. See who invited you, and accept or decline, by {until}: {link}'),
            self::entry(self::ACCEPTED, [Channel::Email, Channel::ChatDirectMessage], '{person} is on your membership with {organization}',
                'Hello {name}. {person} accepted your invitation and is now on your {plan} membership with {organization}.'),
            self::entry(self::DECLINED, [Channel::Email, Channel::ChatDirectMessage], 'Your invitation to {person} was declined',
                'Hello {name}. {person} declined your invitation to the {plan} membership with {organization}. Their place on the plan is free again.'),
            self::entry(self::REMOVED, [Channel::Email, Channel::ChatDirectMessage], 'You are no longer on a membership with {organization}',
                'Hello {name}. You were taken off the {plan} membership with {organization}, and today is your last day on it. To keep coming to the space, join with a membership of your own.'),
        ];
    }

    /**
     * Send one notice, where its reason still holds.
     *
     * @param  string  $key  One of the four keys.
     * @param  string  $recordId  The invitation's public id, or for a taking off the membership's.
     * @param  string  $cause  The moment the invitation as it was last sent runs out, in {@see MOMENT_FORMAT}; for a taking off the person's public id and the day, joined by a dot.
     * @return bool Whether it was handed to the notifier.
     *
     * @throws \LogicException For a key that is not one of the four.
     */
    public function send(string $key, string $recordId, string $cause): bool
    {
        if (! in_array($key, self::KEYS, true)) {
            throw new \LogicException("The plan's people send no notice {$key}.");
        }
        $parameters = ['organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME)];
        if ($key === self::REMOVED) {
            return $this->sendRemoved($recordId, $cause, $parameters);
        }
        $invitation = MembershipInvitation::query()->where('public_id', $recordId)->first();
        $membership = $invitation?->membership;
        if ($invitation === null || ! $membership instanceof Membership) {
            return false;
        }
        $parameters['plan'] = $this->plans->now($membership)->name;
        if ($key === self::INVITED) {
            if (! $this->reader->holdsPlace($invitation) || $invitation->expires_at->format(self::MOMENT_FORMAT) !== $cause) {
                return false;
            }
            $link = $this->links->link($invitation);
            if ($link === null) {
                return false;
            }
            $until = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->days->dayOf($invitation->expires_at));
            $parameters['until'] = $until === false ? '' : $until->format('l j F');
            $this->notifier->send($key, new NotificationTarget(Recipient::address($invitation->email), $parameters, ['link' => $link]), $key.'.'.$invitation->public_id.'.'.$cause);

            return true;
        }
        $answered = $key === self::ACCEPTED ? $invitation->accepted_at : $invitation->declined_at;
        $payer = Person::query()->whereKey($membership->personKey())->first();
        if ($answered === null || $payer === null) {
            return false;
        }
        $parameters['name'] = $payer->display_name;
        $parameters['person'] = $invitation->legal_name;
        $this->notifier->send($key, new NotificationTarget(Recipient::person($payer), $parameters), $key.'.'.$invitation->public_id);

        return true;
    }

    /**
     * Tell a person they were taken off a plan.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $cause  The person's public id and the day, joined by a dot.
     * @param  array<string, string>  $parameters  The parameters so far.
     */
    private function sendRemoved(string $membershipId, string $cause, array $parameters): bool
    {
        $membership = Membership::query()->where('public_id', $membershipId)->first();
        $personId = explode('.', $cause, 2)[0];
        $person = Person::query()->where('public_id', $personId)->whereNull('merged_into_person_id')->first();
        if ($membership === null || $person === null) {
            return false;
        }
        $parameters['plan'] = $this->plans->now($membership)->name;
        $parameters['name'] = $person->display_name;
        $this->notifier->send(self::REMOVED, new NotificationTarget(Recipient::person($person), $parameters), self::REMOVED.'.'.$membershipId.'.'.$cause);

        return true;
    }

    /**
     * One notice.
     *
     * @param  string  $key  Its key.
     * @param  list<Channel>  $channels  Its channels, in the order they are tried.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     */
    private static function entry(string $key, array $channels, string $subject, string $body): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);
        $typed = array_intersect_key(['name' => 'there', 'person' => 'The person you invited'], array_flip($named[1]));

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::MembershipAndAccount,
            channels: $channels,
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: $channels === [Channel::Email] ? [Wording::long($subject, $body)] : [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            secretParameters: in_array('link', $named[1], true) ? ['link'] : [],
        );
    }
}
