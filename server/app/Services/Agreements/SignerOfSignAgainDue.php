<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRecords;
use App\Contracts\SettingsReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\SystemSettings;

/**
 * The person the hook `agreement.signAgainDue` names, told to sign the new version of an agreement by a
 * day (docs/design.md AGR-3, NTF-1, NTF-4): with the agreement's name, the day in words and a link to
 * sign the version that is current when the notice is sent.
 *
 * The notice is sent after the hook, so its reason is checked first, as things stand now, by the one
 * reading of who is asked ({@see AgreementSignatures::askedToSignAgain()}): nobody is told of a person no
 * longer there, of one who has signed the version since, one no longer current, or of a day other than
 * the hook's, so nothing goes once the day has come. A person under 18 is asked, and is not told here.
 */
final readonly class SignerOfSignAgainDue implements NotificationReceivers
{
    /** The parameter that names the agreement. */
    public const string AGREEMENT = 'agreement';

    /** The parameter that gives the day to sign by, in words. */
    public const string SIGN_AGAIN_BY = 'signAgainBy';

    /** The parameter that links to the page that signs the current version. */
    public const string SIGN_LINK = 'signLink';

    /** The path of the portal's agreements on the frontend, before the agreement's key. */
    private const string SIGN_PATH = '/portal/agreements/';

    /** The age from which a person asked is told here. */
    private const int ADULT_AGE = 18;

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  PersonRecords  $people  Finds the person.
     * @param  AgreementBook  $book  Finds the agreement and its current version.
     * @param  AgreementSignatures  $signatures  Whether the person is still asked, and by which day.
     * @param  MembershipDays  $days  The time now.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  SettingsReader  $settings  The frontend's address.
     * @param  PersonAges  $ages  Whether the person is under 18.
     */
    public function __construct(
        private PersonRecords $people,
        private AgreementBook $book,
        private AgreementSignatures $signatures,
        private MembershipDays $days,
        private NoticeValues $values,
        private SettingsReader $settings,
        private PersonAges $ages,
    ) {}

    /**
     * The person, where they are still asked to sign the agreement by the hook's day.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no person, agreement or day.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? throw new \LogicException("The hook {$hook->name->value} names no person, so the notification {$entry->key} has nobody to tell.");
        $key = $hook->facts['agreementKey'] ?? null;
        $day = $hook->facts['signAgainBy'] ?? null;
        if (! is_string($key) || ! is_string($day)) {
            throw new \LogicException("The hook {$hook->name->value} names no agreement or no day.");
        }
        $person = $this->people->find($personId);
        $agreement = $this->book->find($key);
        $age = $person === null ? null : $this->ages->age($person);
        if ($person === null || $agreement === null || ($age !== null && $age < self::ADULT_AGE)) {
            return [];
        }
        $asked = $this->signatures->askedToSignAgain([$person], $agreement, $this->days->now())[$person->id] ?? null;
        if ($asked === null || $asked['signAgainBy'] !== $day) {
            return [];
        }
        $current = $this->book->currentVersions([$agreement])[$agreement->id];

        return [new NotificationTarget(Recipient::person($person), [
            ...$this->values->of($person, $hook),
            self::AGREEMENT => $agreement->name,
            self::SIGN_AGAIN_BY => self::day($day),
            self::SIGN_LINK => rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').self::SIGN_PATH.$agreement->key.'/versions/'.$current->number,
        ])];
    }

    /**
     * A day in words.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    private static function day(string $day): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($date === false) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $date->format(self::DAY_WORDS);
    }
}
