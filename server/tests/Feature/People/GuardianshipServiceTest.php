<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Guardianship;
use App\Models\People\Person;
use App\Support\Contract\AtMost;
use App\Support\People\NewPerson;
use App\Support\Refusal;

/** A guardian is an adult tied to a young person under 18, both by a recorded date of birth (AGE-8, AGE-7). */
final class GuardianshipServiceTest extends PeopleTestCase
{
    private GuardianshipRepository $guardianships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->guardianships = $this->app->make(GuardianshipRepository::class);
    }

    public function test_a_guardian_is_tied_once_and_a_young_person_can_have_two(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor();
        $second = $this->fixture->person(45);

        $this->assertTrue($this->guardianships->add($guardian, $minor));
        $this->assertTrue($this->guardianships->add($second, $minor));

        $this->assertSame(1, $this->stored(Guardianship::class)->where('guardian_person_id', $guardian->id)->where('person_id', $minor->id)->count());
        $this->assertEqualsCanonicalizing([$guardian->id, $second->id], array_map(static fn (Person $person): int => $person->id, $this->guardianships->getGuardians($minor)));
        $this->assertSame([$minor->id], array_map(static fn (Person $person): int => $person->id, $this->guardianships->getChildren($guardian)));
    }

    public function test_a_tie_past_the_most_guardians_of_a_child_or_children_of_a_guardian_is_refused(): void
    {
        $minor = $this->fixture->person(10);
        for ($made = 0; $made < AtMost::MOST_IN_RECORD; $made++) {
            $this->assertTrue($this->guardianships->add($this->fixture->person(40), $minor));
        }
        $guardian = $this->fixture->person(40);
        $refused = $this->guardianships->add($guardian, $minor);
        $this->assertRefused(RefusalCode::InvalidArgument, $refused);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('A person can have at most 100 guardians. Remove one before you add another.', $refused->message);

        for ($made = 0; $made < AtMost::MOST_IN_RECORD; $made++) {
            $this->assertTrue($this->guardianships->add($guardian, $this->fixture->person(10)));
        }
        $this->assertRefused(RefusalCode::InvalidArgument, $this->guardianships->add($guardian, $this->fixture->person(10)));
        $this->assertSame(AtMost::MOST_IN_RECORD, $this->stored(Guardianship::class)->where('guardian_person_id', $guardian->id)->count());
    }

    public function test_each_refusal(): void
    {
        $adult = $this->fixture->person(30);
        $minor = $this->fixture->person(10);
        $teen = $this->fixture->person(17);
        $grown = $this->fixture->person(18);
        $unknown = $this->app->make(PersonRepository::class)->create(new NewPerson('Unknown Age'));

        $this->assertRefused(RefusalCode::SameRecord, $this->guardianships->add($adult, $adult));
        $this->assertRefused(RefusalCode::GuardianNotAdult, $this->guardianships->add($teen, $minor));
        $this->assertRefused(RefusalCode::GuardianNotAdult, $this->guardianships->add($unknown, $minor));
        $this->assertRefused(RefusalCode::NotUnder18, $this->guardianships->add($adult, $grown));
        $this->assertRefused(RefusalCode::NotUnder18, $this->guardianships->add($adult, $unknown));
        $this->assertTrue($this->guardianships->add($grown, $teen));
        $this->assertSame(0, $this->stored(Guardianship::class)->where('person_id', $minor->id)->count());
    }

    public function test_a_guardian_stops_answering_for_a_person_who_turns_18_and_the_row_stays(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor(17);

        $this->travelTo($start->addYear());

        $this->assertSame([], $this->guardianships->getChildren($guardian));
        $this->assertSame([], $this->guardianships->getGuardians($minor), 'Neither side names the other from the eighteenth birthday on.');
        $this->assertSame(1, $this->stored(Guardianship::class)->where('person_id', $minor->id)->count());
    }

    public function test_untying_removes_the_tie_with_an_entry(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor();
        $tie = $this->stored(Guardianship::class)->where('guardian_person_id', $guardian->id)->firstOrFail();

        $this->assertTrue($this->guardianships->remove($guardian, $minor));
        $this->assertFalse($this->guardianships->remove($guardian, $minor));

        $this->assertSame([], $this->guardianships->getGuardians($minor));
        $this->assertSame(1, $this->entries('guardianship', $tie->public_id, 'deleted'));
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  true|Refusal  $result  The answer.
     */
    private function assertRefused(RefusalCode $code, true|Refusal $result): void
    {
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame($code, $result->code);
    }
}
