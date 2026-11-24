<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\People\Guardianships;
use App\Contracts\People\Households;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\PersonRelationships;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\People\NewPerson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A guardian's tie to a child holds while the child is under 18 as the one place that decides it reads
 * them (docs/design.md AGE-7, AGE-8, AGR-8, PRM-15): by the date of birth, else the age saved on them,
 * else the band a plan added them as. While it holds, the guardian is among the child's guardians, the
 * child among the guardian's children, the guardian reads the child's record and signs the guardian's part
 * in the portal, and is taken on paper as the guardian on record, and the child holds the child's side,
 * one record or a list at a time. It ends at 18 by the date of birth, when
 * the saved age is cleared or set to adult, and when the plan's place ends. The full set, since it decides
 * permissions and who is current, with the clock stopped.
 */
final class GuardianTieByAgeTest extends AgreementsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
    }

    public function test_a_child_under_18_by_each_of_the_three_ways_is_tied_reached_and_signed_for_by_their_guardian(): void
    {
        $agreement = $this->agreement();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);
        $cases = [
            'by the date of birth' => $this->people->person(12),
            'by the age they stated' => $this->stated($this->noAge(), 'under18'),
            'by the band a plan added them as' => $this->onPlan($this->noAge(), 0),
        ];

        foreach ($cases as $what => $child) {
            $guardian = $this->tie($child);
            [, $asGuardian] = $this->signedIn(person: $guardian);

            $this->assertSame([$guardian->id], $this->keys($this->guardianships()->guardiansOf($child)), $what);
            $this->assertSame([$child->id], $this->keys($this->guardianships()->childrenOf($guardian)), $what);
            $this->callOperation('GET', "/api/v1/people/{$child->public_id}", headers: $asGuardian)->assertStatus(200);
            $this->callOperation('POST', "/api/v1/people/{$child->public_id}/agreementSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Guardian'], $asGuardian)
                ->assertStatus(201)->assertJsonPath('signer', 'guardian')->assertJsonPath('guardianPersonId', $guardian->public_id);
            $paper = $this->callOperation('POST', "/api/v1/people/{$child->public_id}/paperSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'nameAsSigned' => 'Paper Child'], $as);
            $paper->assertStatus(201);
            $this->assertTrue($this->signatures->isCurrent($child, $agreement, $this->now()), $what);
            $other = $this->onPlan($this->stated($this->noAge(), 'under18'), 0);
            $this->tie($other);
            $this->callOperation('POST', "/api/v1/people/{$other->public_id}/paperSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'guardianNameAsSigned' => 'Paper Guardian', 'guardianPersonId' => $guardian->public_id], $as)
                ->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
            $this->callOperation('GET', "/api/v1/people/{$other->public_id}", headers: $asGuardian)->assertStatus(404);
        }
    }

    public function test_a_guardian_on_record_is_taken_on_paper_for_a_child_under_18_by_a_saved_age(): void
    {
        $agreement = $this->agreement();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);

        foreach ([$this->stated($this->noAge(), 'under18'), $this->onPlan($this->noAge(), 0)] as $child) {
            $guardian = $this->tie($child);

            $this->callOperation('POST', "/api/v1/people/{$child->public_id}/paperSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'nameAsSigned' => 'Paper Child', 'guardianNameAsSigned' => 'Paper Guardian', 'guardianPersonId' => $guardian->public_id], $as)
                ->assertStatus(201)->assertJsonPath('items.1.guardianPersonId', $guardian->public_id);
            $this->assertTrue($this->signatures->isCurrent($child, $agreement, $this->now()));
        }
    }

    public function test_a_list_read_and_the_childs_side_hold_for_a_child_under_18_by_a_saved_age_or_a_plans_band(): void
    {
        $relationships = $this->app->make(PersonRelationships::class);
        $stranger = $this->stated($this->noAge(), 'under18');

        foreach (['by the age they stated' => $this->stated($this->noAge(), 'under18'), 'by the band a plan added them as' => $this->onPlan($this->noAge(), 0)] as $what => $child) {
            $guardian = $this->tie($child);
            $adult = $this->people->person(30);
            DB::transaction(static function () use ($guardian, $adult): void {
                (new Guardianship(['guardian_person_id' => $guardian->id, 'person_id' => $adult->id]))->save();
            });

            $this->assertSame([$child->id => [Relationship::Guardian], $adult->id => [], $stranger->id => []], $relationships->betweenMany($guardian->publicId(), [$child, $adult, $stranger]), $what);
            $this->assertSame([Relationship::Child], $relationships->between($child, $guardian), $what);
            $this->assertSame([$guardian->id => [Relationship::Child]], $relationships->betweenMany($child->publicId(), [$guardian]), $what);
        }
    }

    public function test_the_tie_ends_at_18_by_the_date_of_birth(): void
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(17);
        $birthday = $this->eighteenthBirthday($child);

        $this->travelTo($birthday['lastBefore']);
        $this->assertReached($guardian, $child, true);
        $this->travelTo($birthday['first']);
        $this->assertReached($guardian, $child, false);
    }

    public function test_the_tie_ends_when_the_saved_age_is_cleared_or_set_to_adult(): void
    {
        foreach ([null, 'adult'] as $then) {
            $child = $this->stated($this->noAge(), 'under18');
            $guardian = $this->tie($child);
            $this->assertReached($guardian, $child, true);

            $this->assertReached($guardian, $this->stated($child, $then), false);
        }
    }

    public function test_the_tie_ends_when_the_place_on_the_plan_ends(): void
    {
        $child = $this->noAge();
        $household = $this->planOf($this->people->person(40));
        $this->assertTrue($this->households()->addToPlan($household, $child, 0, ActedBy::person($this->people->person(41))));
        $guardian = $this->tie($child);
        $this->assertReached($guardian, $child, true);

        $this->assertTrue($this->households()->remove($household, $child));

        $this->assertReached($guardian, $child, false);
    }

    public function test_an_adult_has_no_guardians_reach_whatever_an_old_ties_row_says(): void
    {
        $guardian = $this->people->person(42);
        foreach ([$this->people->person(30), $this->stated($this->noAge(), 'adult'), $this->onPlan($this->noAge(), 18), $this->noAge()] as $adult) {
            DB::transaction(static function () use ($guardian, $adult): void {
                (new Guardianship(['guardian_person_id' => $guardian->id, 'person_id' => $adult->id]))->save();
            });

            $this->assertReached($guardian, $adult, false);
        }
    }

    /**
     * Assert whether a guardian's tie to a child holds now, on both sides and in the portal.
     *
     * @param  Person  $guardian  The guardian.
     * @param  Person  $child  The child.
     * @param  bool  $holds  Whether it holds.
     */
    private function assertReached(Person $guardian, Person $child, bool $holds): void
    {
        [, $asGuardian] = $this->signedIn(person: $guardian);
        $this->assertSame($holds ? [$guardian->id] : [], $this->keys($this->guardianships()->guardiansOf($child)));
        $this->assertSame($holds ? [$child->id] : [], $this->keys($this->guardianships()->childrenOf($guardian)));
        $this->callOperation('GET', "/api/v1/people/{$child->public_id}", headers: $asGuardian)->assertStatus($holds ? 200 : 404);
    }

    /**
     * Tie a new adult to a child as their guardian, through the people part's own service.
     *
     * @param  Person  $child  The child.
     */
    private function tie(Person $child): Person
    {
        $guardian = $this->people->person(42);
        $this->assertTrue($this->guardianships()->add($guardian, $child));

        return $guardian;
    }

    /**
     * A person with no date of birth.
     */
    private function noAge(): Person
    {
        return $this->app->make(PersonRecords::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4))));
    }

    /**
     * A person with an age stated, or none, saved on the record through its audited model.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $statedAge  `adult`, `under18` or null.
     */
    private function stated(Person $person, ?string $statedAge): Person
    {
        DB::transaction(static function () use ($person, $statedAge): void {
            $person->setAttribute('stated_age', $statedAge);
            $person->save();
        });

        return $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
    }

    /**
     * A person added in an age band to the plan's household of a new payer, who is no guardian of theirs.
     *
     * @param  Person  $person  The person.
     * @param  int  $ageBand  The age the band starts at.
     */
    private function onPlan(Person $person, int $ageBand): Person
    {
        $payer = $this->people->person(40);
        $this->assertTrue($this->households()->addToPlan($this->planOf($payer), $person, $ageBand, ActedBy::person($payer)));

        return $person;
    }

    /**
     * A household of one paid for by a payer.
     *
     * @param  Person  $payer  Who pays.
     */
    private function planOf(Person $payer): Household
    {
        $household = $this->households()->create($payer);
        $this->assertInstanceOf(Household::class, $household);

        return $household;
    }

    /**
     * The row keys of some people.
     *
     * @param  list<Person>  $people  The people.
     * @return list<int>
     */
    private function keys(array $people): array
    {
        return array_map(static fn (Person $person): int => $person->id, $people);
    }

    /**
     * The guardians on record.
     */
    private function guardianships(): Guardianships
    {
        return $this->app->make(Guardianships::class);
    }

    /**
     * The households.
     */
    private function households(): Households
    {
        return $this->app->make(Households::class);
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
