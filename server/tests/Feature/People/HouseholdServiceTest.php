<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Households;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Refusal;

/**
 * A household is people paid for together by one payer who is one of them, and a person is in at most
 * one (docs/design.md MEM-2).
 */
final class HouseholdServiceTest extends PeopleTestCase
{
    private Households $households;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->households = $this->app->make(Households::class);
    }

    public function test_a_household_holds_its_payer_and_its_people(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->household();

        $this->assertSame($payer->id, $this->households->payer($household)->id);
        $this->assertEqualsCanonicalizing([$payer->id, $adult->id, $minor->id], $this->ids($this->households->people($household)));
        $this->assertSame($household->id, $this->households->of($minor)?->id);
        $this->assertSame($household->id, $this->households->find($household->public_id)?->id);
        $this->assertNull($this->households->find('nope'));
    }

    public function test_a_person_is_in_one_household_only(): void
    {
        ['household' => $household, 'adult' => $adult] = $this->fixture->household();
        $other = $this->households->create($this->fixture->person());
        $this->assertInstanceOf(Household::class, $other);

        $this->assertRefused(RefusalCode::HouseholdConflict, $this->households->add($other, $adult));
        $this->assertRefused(RefusalCode::HouseholdConflict, $this->households->create($adult));
        $this->assertTrue($this->households->add($household, $adult));
        $this->assertSame($household->id, $this->households->of($adult)?->id);
    }

    public function test_the_payer_is_replaced_before_leaving(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->fixture->household();
        $stranger = $this->fixture->person();

        $this->assertRefused(RefusalCode::StillDependedOn, $this->households->remove($household, $payer));
        $this->assertRefused(RefusalCode::UnknownReference, $this->households->changePayer($household, $stranger));
        $this->assertRefused(RefusalCode::UnknownReference, $this->households->remove($household, $stranger));
        $this->assertTrue($this->households->changePayer($household, $adult));
        $this->assertTrue($this->households->remove($household, $payer));

        $this->assertNull($this->households->of($payer));
        $this->assertSame($adult->id, $this->households->payer($household)->id);
    }

    public function test_each_change_decides_from_the_stored_payer_not_the_model_it_was_handed(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->fixture->household();
        $loadedBefore = $this->stored(Household::class)->whereKey($household->id)->firstOrFail();
        $this->assertTrue($this->households->changePayer($household, $adult));

        $this->assertRefused(RefusalCode::StillDependedOn, $this->households->remove($loadedBefore, $adult));
        $this->assertTrue($this->households->remove($loadedBefore, $payer));

        $stored = $this->stored(Household::class)->whereKey($household->id)->firstOrFail();
        $this->assertSame($adult->id, $stored->payer_person_id);
        $this->assertSame($household->id, $this->households->of($adult)?->id);
        $this->assertSame($adult->id, $household->payer_person_id);
    }

    /**
     * The row keys of some people.
     *
     * @param  list<Person>  $people  The people.
     * @return list<int>
     */
    private function ids(array $people): array
    {
        return array_map(static fn (Person $person): int => $person->id, $people);
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  true|Household|Refusal  $answer  The answer.
     */
    private function assertRefused(RefusalCode $code, true|Household|Refusal $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame($code, $answer->code);
    }
}
