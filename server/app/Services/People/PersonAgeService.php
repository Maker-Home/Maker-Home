<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Support\People\AgeBand;
use App\Support\People\PeopleSettings;
use Psr\Clock\ClockInterface;

/**
 * A person's age and band, from the date of birth and the clock (docs/design.md AGE-1, AGE-2, AGE-7).
 *
 * The day counts in the organization's time zone, the setting `organizationTimeZone` the system part
 * declares; a reader without it fails rather than count in another zone. A birthday on 29 February
 * comes on 1 March in a year without one. The bands are the setting `ageBands`: the age each band
 * starts at, youngest first, the first being 0, read by the same function that checks it is stored.
 * Being 18 is the law's line, which no setting moves (AGE-7, PRM-15).
 */
final readonly class PersonAgeService implements PersonAges
{
    /** The age a person is an adult at. */
    public const int ADULT_AGE = 18;

    /**
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  The bands and the organization's time zone.
     */
    public function __construct(
        private ClockInterface $clock,
        private SettingsReader $settings,
    ) {}

    /**
     * The age in whole years on a day.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $date  The day.
     */
    #[\Override]
    public function getAgeOnDate(Person $person, \DateTimeImmutable $date): ?int
    {
        $born = $person->dateOfBirth();
        if ($born === null) {
            return null;
        }
        $today = $date->setTimezone($this->zone());
        $age = (int) $today->format('Y') - (int) $born->format('Y');
        if ($today->format('md') < $born->format('md')) {
            $age--;
        }

        return $age;
    }

    /**
     * The age today.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getAge(Person $person): ?int
    {
        return $this->getAgeOnDate($person, $this->clock->now());
    }

    /**
     * The band today.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getBand(Person $person): ?AgeBand
    {
        return $this->getBandAt($person, $this->clock->now());
    }

    /**
     * The band on the organization's day of a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function getBandAt(Person $person, \DateTimeImmutable $at): ?AgeBand
    {
        $age = $this->getAgeOnDate($person, $at);
        if ($age === null) {
            return null;
        }
        foreach ($this->listBands() as $band) {
            if ($band->contains($age)) {
                return $band;
            }
        }

        return null;
    }

    /**
     * The bands as set now.
     *
     * @return list<AgeBand>
     *
     * @throws \LogicException When the stored setting is not a rising list of ages from 0, which its
     *                         check refuses to store.
     */
    #[\Override]
    public function listBands(): array
    {
        $bands = PeopleSettings::ageBands($this->settings->structured(PeopleSettings::AGE_BANDS));
        if (is_string($bands)) {
            throw new \LogicException("The stored age bands cannot be read: {$bands}");
        }

        return $bands;
    }

    /**
     * Today in the organization's zone, at its midnight there.
     */
    #[\Override]
    public function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone($this->zone())->setTime(0, 0);
    }

    /**
     * Whether 18 or older by a recorded date of birth.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isKnownAdult(Person $person): bool
    {
        $age = $this->getAge($person);

        return $age !== null && $age >= self::ADULT_AGE;
    }

    /**
     * Whether under 18 by a recorded date of birth.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isKnownUnder18(Person $person): bool
    {
        $age = $this->getAge($person);

        return $age !== null && $age < self::ADULT_AGE;
    }

    /**
     * The organization's time zone.
     *
     * @throws \LogicException When the setting is not declared, or its value is not a zone name.
     */
    private function zone(): \DateTimeZone
    {
        $name = $this->settings->text(PeopleSettings::TIME_ZONE);
        try {
            return new \DateTimeZone($name);
        } catch (\Exception $exception) {
            throw new \LogicException('The organization\'s time zone is not a zone name.', 0, $exception);
        }
    }
}
