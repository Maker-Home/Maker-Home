<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\WorkingTable;
use App\Jobs\People\SendAgeBandNotice;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\People\AgeBand;
use App\Support\People\PeopleSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The notice ahead of a birthday that moves a person into another age band (docs/design.md AGE-7, AGE-2):
 * the setting `ageBandNoticeDays` before the day, the person and each of their guardians on record are
 * told the day, the age and the band whose rules apply from it, and at 18 that from then on the person
 * signs each agreement as an adult and signs it again, since neither signature given while under 18
 * counts any more (AGR-8). Nothing is changed by it: the band is worked out from the date of
 * birth whenever it is asked (AGE-1), so the rules move on the day whether or not anyone was told.
 *
 * Each change of band is claimed once for the person in the working table `age_band_announcements`, in
 * the transaction that pushes the notice's job, so a run made twice tells nobody twice. The job checks
 * when it sends that the birthday is still ahead and still starts a band. The notice cannot be switched
 * off, since it is about the person's own access and agreements (NTF-3).
 */
final readonly class AgeBandNotices
{
    /** A birthday that moves a person into another age band, told ahead. */
    public const string CHANGING = 'person.ageBandChanging';

    /** The age from which a person signs each agreement themselves. */
    private const int ADULT_AGE = PersonAgeService::ADULT_AGE;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l j F';

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['name' => 'Sample Person', 'person' => 'Sample Person', 'day' => 'Saturday 4 May', 'age' => '16', 'band' => '16 to 17', 'signAgain' => ''];

    /**
     * @param  Notifier  $notifier  Sends it.
     * @param  PersonAges  $ages  Ages, bands and today.
     * @param  GuardianshipRepository  $guardianships  Each person's guardians.
     * @param  WorkingStore  $store  The claims.
     * @param  ConnectionResolverInterface  $connections  The transaction a claim and its job are written in. Its default connection is asked at each call.
     * @param  Dispatcher  $jobs  Pushes each notice's job.
     * @param  ClockInterface  $clock  The moment a claim is made.
     * @param  SettingsReader  $settings  How many days ahead.
     */
    public function __construct(
        private Notifier $notifier,
        private PersonAges $ages,
        private GuardianshipRepository $guardianships,
        private WorkingStore $store,
        private ConnectionResolverInterface $connections,
        private Dispatcher $jobs,
        private ClockInterface $clock,
        private SettingsReader $settings,
    ) {}

    /**
     * The notice, as the catalogue of notifications holds it.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $subject = '{person} turns {age} on {day}';
        $body = 'Hello {name}. On {day}, {person} turns {age}. The age rules for {band} apply from that day.{signAgain}';
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return [new NotificationEntry(
            key: self::CHANGING,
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
     * Claim and push the notice of every birthday within the setting's days that moves a person into
     * another band, each once.
     *
     * @return int How many were claimed now.
     */
    public function announce(): int
    {
        $today = $this->ages->today();
        $through = $today->modify('+'.$this->settings->integer(PeopleSettings::AGE_BAND_NOTICE_DAYS).' days');
        $claimed = 0;
        foreach ($this->ages->listBands() as $band) {
            if ($band->from === 0) {
                continue;
            }
            foreach ($this->bornToTurnBetween($band->from, $today, $through) as $person) {
                $claimed += $this->once($person->public_id, $band->from);
            }
        }

        return $claimed;
    }

    /**
     * Send the notice of a person turning an age to the person and each of their guardians, where the
     * birthday is still ahead and still starts a band.
     *
     * @param  string  $personId  The person's public id.
     * @param  int  $turns  The age they turn, the first of the band.
     * @return bool Whether it was handed to the notifier: false for a person gone or merged, a date of
     *              birth that no longer makes the birthday come within the setting's days, and an age
     *              that no longer starts a band.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function send(string $personId, int $turns): bool
    {
        $person = Person::query()->where('public_id', $personId)->first();
        $band = $this->bandFrom($turns);
        $day = $person === null || $person->isMerged() ? null : $this->birthday($person, $turns);
        $today = $this->ages->today();
        $through = $today->modify('+'.$this->settings->integer(PeopleSettings::AGE_BAND_NOTICE_DAYS).' days');
        if ($person === null || $band === null || $day === null || $day <= $today || $day > $through) {
            return false;
        }
        $parameters = [
            'person' => $person->display_name,
            'day' => $day->format(self::DAY_WORDS),
            'age' => (string) $turns,
            'band' => self::bandWords($band),
            'signAgain' => $turns === self::ADULT_AGE ? ' From then on they sign each agreement as an adult, so they sign again then: what they and a parent or guardian signed before no longer counts.' : '',
        ];
        $origin = self::CHANGING.'.'.$personId.'.'.$turns;
        foreach ([$person, ...$this->guardianships->getGuardians($person)] as $told) {
            $this->notifier->send(self::CHANGING, new NotificationTarget(Recipient::person($told), ['name' => $told->display_name, ...$parameters]), $origin);
        }

        return true;
    }

    /**
     * The day a person turns an age, in the organization's zone at its midnight: a birthday on 29
     * February comes on 1 March in a year without one, as their age is counted.
     *
     * @param  Person  $person  The person.
     * @param  int  $age  The age, above 0.
     * @return ?\DateTimeImmutable Null with no date of birth on record.
     */
    public function birthday(Person $person, int $age): ?\DateTimeImmutable
    {
        $born = $person->dateOfBirth();
        if ($born === null) {
            return null;
        }
        $year = (int) $born->format('Y') + $age;
        $monthDay = $born->format('m-d');
        if ($monthDay === '02-29' && ! checkdate(2, 29, $year)) {
            $monthDay = '03-01';
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%s', $year, $monthDay), $this->ages->today()->getTimezone());
        if ($day === null || $this->ages->getAgeOnDate($person, $day) !== $age || $this->ages->getAgeOnDate($person, $day->subDay()) !== $age - 1) {
            return null;
        }

        return $day->toDateTimeImmutable();
    }

    /**
     * The people standing, with a date of birth on record, who turn an age after one day and on or
     * before another. The dates of birth are read a day wider on each side, and each birthday is then
     * counted as the age is.
     *
     * @param  int  $age  The age.
     * @param  \DateTimeImmutable  $after  The day after which.
     * @param  \DateTimeImmutable  $through  The last day.
     * @return list<Person>
     */
    private function bornToTurnBetween(int $age, \DateTimeImmutable $after, \DateTimeImmutable $through): array
    {
        $from = CarbonImmutable::instance($after)->subYearsNoOverflow($age)->format('Y-m-d');
        $until = CarbonImmutable::instance($through)->subYearsNoOverflow($age)->addDay()->format('Y-m-d');
        $found = [];
        foreach (Person::query()->whereNull('merged_into_person_id')->whereBetween('date_of_birth', [$from, $until])->orderBy('id')->get() as $person) {
            $day = $this->birthday($person, $age);
            if ($day !== null && $day > $after && $day <= $through) {
                $found[] = $person;
            }
        }

        return $found;
    }

    /**
     * Claim the notice of one person turning one age and, where it is new, push its job, in one
     * transaction.
     *
     * @param  string  $personId  The person's public id.
     * @param  int  $turns  The age.
     * @return int 1 where it was claimed now, 0 where it was before.
     */
    private function once(string $personId, int $turns): int
    {
        return $this->connections->connection()->transaction(function () use ($personId, $turns): int {
            $claimed = $this->store->statement(
                WorkingTable::AgeBandAnnouncements,
                'INSERT INTO age_band_announcements (subject_id, turns, announced_at) VALUES (?, ?, ?::timestamptz) ON CONFLICT (subject_id, turns) DO NOTHING',
                [$personId, $turns, CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return 0;
            }
            $this->jobs->dispatch(new SendAgeBandNotice($personId, $turns));

            return 1;
        });
    }

    /**
     * The band that starts at an age, as the bands are set now.
     *
     * @param  int  $from  The age.
     */
    private function bandFrom(int $from): ?AgeBand
    {
        foreach ($this->ages->listBands() as $band) {
            if ($band->from === $from && $from > 0) {
                return $band;
            }
        }

        return null;
    }

    /**
     * A band in words: "16 to 17", "18 and over", or one age alone.
     *
     * @param  AgeBand  $band  The band.
     */
    private static function bandWords(AgeBand $band): string
    {
        if ($band->until === null) {
            return "{$band->from} and over";
        }
        $last = $band->until - 1;

        return $last === $band->from ? (string) $band->from : "{$band->from} to {$last}";
    }
}
