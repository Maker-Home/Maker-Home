<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\RandomSource;
use App\Enums\People\SignInAddressResult;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\People\EmergencyContact;
use App\Support\People\NewPerson;
use App\Support\People\PostalAddress;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * People for tests and for sample data (docs/codingStandards.md, Tests), built through the people
 * part's services as an operation would build them, never by writing rows.
 *
 * Every name and address carries a random tail, so what one test makes never meets what another made.
 * Ages are counted back from today as {@see PersonAges} counts it, in the organization's zone, so a
 * person made as twelve is twelve whatever the day and the hour. The caller sets who is acting; each service opens its own transaction, or joins the caller's.
 */
final readonly class PersonFixture
{
    /**
     * @param  PersonRepository  $people  Makes people.
     * @param  SignInAddressRepository  $signIns  Gives a sign-in address.
     * @param  HouseholdRepository  $households  Makes households.
     * @param  GuardianshipRepository  $guardianships  Ties guardians.
     * @param  SuspensionRepository  $suspensions  Suspends people.
     * @param  PersonAges  $ages  Today, as ages count it.
     * @param  RandomSource  $random  The tail of every name.
     */
    public function __construct(
        private PersonRepository $people,
        private SignInAddressRepository $signIns,
        private HouseholdRepository $households,
        private GuardianshipRepository $guardianships,
        private SuspensionRepository $suspensions,
        private PersonAges $ages,
        private RandomSource $random,
    ) {}

    /**
     * A person of a given age, with an email address messages go to, and no sign-in.
     *
     * @param  int  $age  Their age today, in whole years.
     * @param  ?string  $name  Their name, both legal and display; a made-up one when null.
     * @param  ?string  $email  Their email address; a made-up one when null.
     */
    public function person(int $age = 34, ?string $name = null, ?string $email = null): Person
    {
        $tail = $this->tail();

        return $this->people->create(new NewPerson(
            legalName: $name ?? "Sample Person {$tail}",
            dateOfBirth: $this->bornYearsAgo($age),
            email: $email ?? "person-{$tail}@example.org",
        ));
    }

    /**
     * A person with every detail filled in: phone, postal address and emergency contact.
     *
     * @param  int  $age  Their age today.
     */
    public function personWithEveryDetail(int $age = 41): Person
    {
        $tail = $this->tail();

        return $this->people->create(new NewPerson(
            legalName: "Sample Person {$tail}",
            dateOfBirth: $this->bornYearsAgo($age),
            email: "person-{$tail}@example.org",
            phone: sprintf('+1 555 %03d %04d', $this->random->integer(100, 999), $this->random->integer(0, 9999)),
            postalAddress: new PostalAddress(["{$tail} Sample Street"], 'Sample City', 'Sample Region', '00000', 'US'),
            emergencyContact: new EmergencyContact("Sample Contact {$tail}", '+1 555 0100 0000', 'Friend'),
        ));
    }

    /**
     * A person who signs in, with an address of their own.
     *
     * @param  int  $age  Their age today.
     *
     * @throws \LogicException When the made-up address is somehow taken.
     */
    public function withSignIn(int $age = 34): Person
    {
        $person = $this->person($age);
        if ($this->signIns->changeOwnAddress($person, 'signin-'.$this->tail().'@example.org') !== SignInAddressResult::Changed) {
            throw new \LogicException('The sample sign-in address was not given.');
        }

        return $person;
    }

    /**
     * A young person and an adult who is their guardian.
     *
     * @param  int  $age  The young person's age, under 18.
     * @return array{guardian: Person, minor: Person}
     */
    public function guardianAndMinor(int $age = 12): array
    {
        $guardian = $this->person(42);
        $minor = $this->person($age);
        $this->accepted($this->guardianships->add($guardian, $minor));

        return ['guardian' => $guardian, 'minor' => $minor];
    }

    /**
     * A household: an adult who pays, another adult and a young person, the payer the young person's
     * guardian.
     *
     * @return array{household: Household, payer: Person, adult: Person, minor: Person}
     */
    public function household(): array
    {
        ['guardian' => $payer, 'minor' => $minor] = $this->guardianAndMinor(10);
        $adult = $this->person(39);
        $household = $this->households->create($payer);
        if ($household instanceof Refusal) {
            throw new \LogicException("The sample household was refused: {$household->devMessage}");
        }
        $this->accepted($this->households->add($household, $adult));
        $this->accepted($this->households->add($household, $minor));

        return ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor];
    }

    /**
     * A person suspended now, by another person, until lifted.
     *
     * @param  ?Person  $by  Who suspends them; a new adult when null.
     *
     * @throws \LogicException When the suspension is refused.
     */
    public function suspended(?Person $by = null): Person
    {
        $person = $this->person();
        $suspension = $this->suspensions->suspend($person, 'Sample suspension.', ActedBy::person($by ?? $this->person(50)));
        if ($suspension instanceof Refusal) {
            throw new \LogicException("The sample suspension was refused: {$suspension->devMessage}");
        }

        return $person;
    }

    /**
     * The people loaded as sample data: one of each shape above.
     *
     * @return list<Person>
     */
    public function samples(): array
    {
        $household = $this->household();

        return [
            $this->withSignIn(),
            $this->personWithEveryDetail(),
            $household['payer'],
            $household['adult'],
            $household['minor'],
            $this->suspended(),
        ];
    }

    /**
     * The day a person of an age was born on, counted back from today in the organization's zone.
     *
     * @param  int  $age  The age in whole years.
     */
    public function bornYearsAgo(int $age): \DateTimeImmutable
    {
        return CarbonImmutable::instance($this->ages->today())->subYearsNoOverflow($age);
    }

    /**
     * Stop at a refusal a fixture should never meet.
     *
     * @param  true|Refusal  $result  What a service answered.
     *
     * @throws \LogicException When it refused.
     */
    private function accepted(true|Refusal $result): void
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample was refused: {$result->devMessage}");
        }
    }

    /**
     * A random tail of eight hex digits.
     */
    private function tail(): string
    {
        return bin2hex($this->random->bytes(4));
    }
}
