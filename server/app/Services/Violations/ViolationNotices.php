<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Models\People\Person;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The two notices to a person about a violation (docs/design.md VIO-6, NTF-3): that one was recorded on them,
 * and that one was withdrawn, each sent only where the violation's type told the person, to the person and to
 * each guardian while the person is under 18 (AGE-8). A notice names the type, the day it happened, the words for
 * the person where there are any, and the day it stops counting. It names nobody who recorded or reported it,
 * and carries no file, no link and none of the admins' words. The type, the day, the words and the day it stops counting are secret parameters, so the message kept to the person holds none of them, and the subject names none. Neither can be switched off. Each checks its
 * reason as it sends: a recording withdrawn meanwhile tells nothing of the recording.
 */
final readonly class ViolationNotices
{
    /** A violation recorded. */
    public const string RECORDED = 'violation.recorded';

    /** A violation withdrawn. */
    public const string WITHDRAWN = 'violation.withdrawn';

    /** How a day is written in a notice. */
    private const string DAY_WORDS = 'j F Y';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'violationType' => 'Safety violation', 'day' => '4 May', 'words' => 'Please wear eye protection at the lathe.', 'countsUntil' => '4 May next year'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  Violations  $violations  The violation, and whether it still stands.
     * @param  GuardianshipRepository  $guardianships  The guardians of a person under 18.
     * @param  SettingsReader  $settings  The organization's name and time zone.
     */
    public function __construct(
        private Notifier $notifier,
        private Violations $violations,
        private GuardianshipRepository $guardianships,
        private SettingsReader $settings,
    ) {}

    /**
     * The two notices, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $recorded = 'A {violationType} was recorded on {name} at {organization} for {day}. {words} It counts until {countsUntil}. To talk about it, speak to a board member.';
        $withdrawn = 'The {violationType} recorded on {name} at {organization} for {day} was withdrawn. It no longer counts.';

        return [
            new NotificationEntry(
                key: self::RECORDED,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('A message about your membership at {organization}', $recorded), Wording::short($recorded)],
                samples: self::SAMPLES,
                secretParameters: ['violationType', 'day', 'words', 'countsUntil'],
                group: NotificationGroup::MembershipAndAccount,
            ),
            new NotificationEntry(
                key: self::WITHDRAWN,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('A message about your membership at {organization}', $withdrawn), Wording::short($withdrawn)],
                samples: ['name' => self::SAMPLES['name'], 'organization' => self::SAMPLES['organization'], 'violationType' => self::SAMPLES['violationType'], 'day' => self::SAMPLES['day']],
                secretParameters: ['violationType', 'day'],
                group: NotificationGroup::MembershipAndAccount,
            ),
        ];
    }

    /**
     * Send the notice of a violation recorded, where its type tells the person and it is not withdrawn.
     *
     * @param  string  $violationId  The violation's public id.
     * @return bool Whether it was handed to the notifier.
     */
    public function sendRecorded(string $violationId): bool
    {
        $found = $this->found($violationId);
        if ($found === null || $found[0]->withdrawn_at !== null) {
            return false;
        }
        [$violation, $person, $type] = $found;
        $secrets = [
            ...$this->secrets($violation, $type),
            'words' => $violation->words_for_person ?? '',
            'countsUntil' => $this->day(Violations::countsUntil($violation)),
        ];
        $this->tell(self::RECORDED, $person, $this->common($person), $secrets, $violation);

        return true;
    }

    /**
     * Send the notice of a violation withdrawn, where its type told the person.
     *
     * @param  string  $violationId  The violation's public id.
     * @return bool Whether it was handed to the notifier.
     */
    public function sendWithdrawn(string $violationId): bool
    {
        $found = $this->found($violationId);
        if ($found === null || $found[0]->withdrawn_at === null) {
            return false;
        }
        [$violation, $person, $type] = $found;
        $this->tell(self::WITHDRAWN, $person, $this->common($person), $this->secrets($violation, $type), $violation);

        return true;
    }

    /**
     * The violation, its person and its type, where it tells the person and its person is on file and not merged away.
     *
     * @param  string  $violationId  The violation's public id.
     * @return ?array{0: Violation, 1: Person, 2: ViolationType}
     */
    private function found(string $violationId): ?array
    {
        $violation = $this->violations->find($violationId);
        if ($violation === null || ! $violation->person_is_told) {
            return null;
        }
        $person = Person::query()->whereKey($violation->person_id)->first();
        $type = ViolationType::query()->whereKey($violation->violation_type_id)->first();
        if ($person === null || $person->isMerged() || $type === null) {
            return null;
        }

        return [$violation, $person, $type];
    }

    /**
     * The plain parameters both notices carry: the person's name and the organization's.
     *
     * @param  Person  $person  Its person.
     * @return array<string, string>
     */
    private function common(Person $person): array
    {
        return [
            'name' => $person->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
        ];
    }

    /**
     * The secret parameters both notices carry, which go into the message and are kept nowhere else (MSG-8),
     * so the copy kept to the person holds neither the type nor the day.
     *
     * @param  Violation  $violation  The violation.
     * @param  ViolationType  $type  Its type.
     * @return array<string, string>
     */
    private function secrets(Violation $violation, ViolationType $type): array
    {
        return [
            'violationType' => $type->name,
            'day' => $this->day($violation->occurred_at),
        ];
    }

    /**
     * Send one notice to the person and to each guardian while they are under 18.
     *
     * @param  string  $key  The notice.
     * @param  Person  $person  The person.
     * @param  array<string, string>  $parameters  Its plain parameters.
     * @param  array<string, string>  $secrets  Its secret parameters.
     * @param  Violation  $violation  The violation, which makes each message once.
     */
    private function tell(string $key, Person $person, array $parameters, array $secrets, Violation $violation): void
    {
        $origin = $key.'.'.$violation->public_id;
        $this->notifier->send($key, new NotificationTarget(Recipient::person($person), $parameters, $secrets), $origin);
        foreach ($this->guardianships->getGuardians($person) as $guardian) {
            $this->notifier->send($key, new NotificationTarget(Recipient::person($guardian), $parameters, $secrets), $origin);
        }
    }

    /**
     * A moment's day in the organization's time zone, in words.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private function day(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)))->format(self::DAY_WORDS);
    }
}
