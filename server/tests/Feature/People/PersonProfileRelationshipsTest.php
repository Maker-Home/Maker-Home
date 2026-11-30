<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\Person;
use App\Models\People\ProfileFieldValue;
use App\Models\WebsiteDirectory\WebsiteDirectoryListing;

/**
 * The person operations of the directory tag called by each relationship a household or a guardianship
 * gives (docs/design.md PRM-15, SEC-10, DIR-1, MEM-13): nobody but the person reads or changes their
 * listing, a guardian sets a child's values, and the payer, another adult and a person under 18 on the
 * account set none of another's; each refused call is answered as for an id that names nobody, and
 * changes nothing.
 */
final class PersonProfileRelationshipsTest extends PersonProfileTestCase
{
    /** The tests of the website directory's operations, skipped while it is switched off until its form is decided again (DIR-1 to DIR-5). */
    private const array SWITCHED_OFF = ['test_nobody_on_a_household_or_a_guardian_or_a_child_reads_or_changes_another_persons_listing'];

    #[\Override]
    protected function setUp(): void
    {
        if (in_array($this->name(), self::SWITCHED_OFF, true)) {
            $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
        }
        parent::setUp();
    }

    public function test_nobody_on_a_household_or_a_guardian_or_a_child_reads_or_changes_another_persons_listing(): void
    {
        ['adult' => $adult, 'minor' => $minor, 'payer' => $payer] = $this->fixture->family();
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor();
        $calls = [
            'the payer, of another adult' => [$payer, $adult],
            'another adult, of the payer' => [$adult, $payer],
            'a person under 18, of the payer' => [$minor, $payer],
            'a payer who is their guardian, of a person under 18' => [$payer, $minor],
            'a guardian, of a child' => [$guardian, $child],
            'a child, of their guardian' => [$child, $guardian],
        ];

        foreach ($calls as $who => [$caller, $person]) {
            [, $as] = $this->signedIn(person: $caller);
            $path = $this->personPath($person, 'websiteDirectoryListing');
            $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/websiteDirectoryListing', headers: $as);
            $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(403);
            $this->assertSame($unknown->getContent(), $read->getContent(), "{$who} is answered as for an id that names nobody.");
            $this->callOperation('PUT', $path, ['listed' => true], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(403);
            $this->assertSame(0, $this->stored(WebsiteDirectoryListing::class)->where('person_id', $person->id)->count(), "{$who} lists nobody.");
        }
    }

    public function test_a_guardian_sets_and_reads_a_childs_values_and_nobody_else_on_the_account_sets_another_persons(): void
    {
        ['adult' => $adult, 'minor' => $minor, 'payer' => $payer] = $this->fixture->family();
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor();
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $pronouns = $this->field(ProfileFieldVisibility::Profile);
        [, $asGuardian] = $this->signedIn(person: $guardian);

        $this->callOperation('PUT', $this->personPath($child, 'profileFields'), ['values' => [['fieldKey' => $skills->key, 'value' => 'Robotics']]], $this->withTagOf('/api/v1/people/'.$child->public_id, $asGuardian))
            ->assertStatus(200)->assertJsonPath('profileFields.0.value', 'Robotics');
        $this->callOperation('GET', '/api/v1/people/'.$child->public_id, headers: $asGuardian)->assertStatus(200)->assertJsonPath('profileFields.0.value', 'Robotics');

        foreach (['the payer, of another adult' => [$payer, $adult], 'another adult, of the payer' => [$adult, $payer], 'a person under 18, of another adult' => [$minor, $adult]] as $who => [$caller, $person]) {
            [, $as] = $this->signedIn(person: $caller);
            $this->callOperation('PUT', $this->personPath($person, 'profileFields'), ['values' => [['fieldKey' => $pronouns->key, 'value' => 'set by another']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(403);
            $this->assertNoValues($person, "{$who} sets nothing.");
        }
    }

    /**
     * Assert that a person has no value of any field.
     *
     * @param  Person  $person  The person.
     * @param  string  $message  Why.
     */
    private function assertNoValues(Person $person, string $message): void
    {
        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->where('person_id', $person->id)->count(), $message);
    }
}
