<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;

/**
 * People in each state the access check answers for (docs/design.md ACC-2, ACC-3, MEM-6), for tests,
 * built through the people and memberships parts' services as an operation would build them, never by
 * writing rows. Each is a person of their own, with the name given or a made-up one, on a plan of their
 * own, in the state they are named for today, and current in the agreement that is named, an agreement of its own
 * named in the stored settings where none is, since every door and tool asks it (AGR-4). The caller sets who is acting.
 */
final readonly class AccessCheckFixture
{
    /**
     * @param  PersonFixture  $people  Makes the people.
     * @param  MembershipFixture  $plans  Makes the plans, and counts days from today.
     * @param  MembershipRepository  $memberships  Opens memberships and records their spans.
     * @param  SuspensionRepository  $suspensions  Suspends a person.
     * @param  SignedAgreementFixture  $signedAgreements  Signs the agreement that is named.
     */
    public function __construct(
        private PersonFixture $people,
        private MembershipFixture $plans,
        private MembershipRepository $memberships,
        private SuspensionRepository $suspensions,
        private SignedAgreementFixture $signedAgreements,
    ) {}

    /**
     * A member in good standing: paid from ten days ago to twenty days on.
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     */
    public function inGoodStanding(?string $name = null): Person
    {
        return $this->paid($this->people->person(name: $name), -10, 20);
    }

    /**
     * A member whose last paid day was three days ago, inside the grace period.
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     */
    public function inGrace(?string $name = null): Person
    {
        return $this->paid($this->people->person(name: $name), -33, -3);
    }

    /**
     * A member whose last paid day was thirty days ago, well past the grace period.
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     */
    public function lapsed(?string $name = null): Person
    {
        return $this->paid($this->people->person(name: $name), -60, -30);
    }

    /**
     * A person whose joining is started and not finished: a membership opened and never paid.
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     */
    public function pending(?string $name = null): Person
    {
        $person = $this->signed($this->people->person(name: $name));
        $this->accepted($this->memberships->create(new NewMembership($person, $this->plan())));

        return $person;
    }

    /**
     * A member whose paid first term waits for a program (docs/design.md MEM-24): their payment recorded the span
     * from five days ago with no last day, so they stand pending until the term starts.
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     * @return array{0: Person, 1: Membership}
     */
    public function firstTermWaiting(?string $name = null): array
    {
        $person = $this->signed($this->people->person(name: $name));
        $membership = $this->accepted($this->memberships->create(new NewMembership($person, $this->plan())));
        $this->accepted($this->memberships->recordPeriod($membership, $this->plans->day(-5), null, MembershipWriter::Payment));

        return [$person, $membership];
    }

    /**
     * A member in good standing who is suspended now, until lifted.
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     *
     * @throws \LogicException When the suspension is refused.
     */
    public function suspended(?string $name = null): Person
    {
        $person = $this->inGoodStanding($name);
        $this->accepted($this->suspensions->suspend($person, 'Sample suspension.', ActedBy::person($this->people->person(50))));

        return $person;
    }

    /**
     * A nonmember: a person no membership covers.
     *
     * @param  ?string  $name  Their name; a made-up one when null.
     */
    public function nonmember(?string $name = null): Person
    {
        return $this->signed($this->people->person(name: $name));
    }

    /**
     * A person current in the agreement that is named, one of its own named where none is.
     *
     * @param  Person  $person  The person.
     */
    private function signed(Person $person): Person
    {
        $this->signedAgreements->current($person);

        return $person;
    }

    /**
     * Give a person a membership with one paid span, and answer the person.
     *
     * @param  Person  $person  The person.
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     */
    private function paid(Person $person, int $from, int $through): Person
    {
        $this->membershipOf($person, $from, $through);

        return $this->signed($person);
    }

    /**
     * A membership of a person with one paid span.
     *
     * @param  Person  $person  The holder.
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     */
    private function membershipOf(Person $person, int $from, int $through): Membership
    {
        $membership = $this->accepted($this->memberships->create(new NewMembership($person, $this->plan())));
        $this->accepted($this->memberships->recordPeriod($membership, $this->plans->day($from), $this->plans->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * A plan of the person's own, with the grace period of the plans' fixture.
     */
    private function plan(): Plan
    {
        return $this->plans->plan();
    }

    /**
     * Stop at a refusal a fixture should never meet.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $result  What a service answered.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private function accepted(object $result): object
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample was refused: {$result->devMessage}");
        }

        return $result;
    }
}
