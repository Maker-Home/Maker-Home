<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\People\SignInAddressResult;
use App\Models\People\Person;
use App\Support\Hooks\HookAnnouncement;
use App\Support\People\NewPerson;
use App\Support\People\PostalAddress;
use App\Support\People\UpdateDetailsRequest;

/**
 * The four hooks about a person (`docs/reference/pluginsAndHooks.md`, INT-7, INT-8, R89): `person.created`,
 * `person.updated`, `person.merged` and `signInAddress.changed` each carry ids and the names of the
 * fields that changed, and no value of the person, so what reaches a subscription marked as carrying
 * personal data is what reaches any other.
 */
final class PersonHooksTest extends PeopleTestCase
{
    public function test_a_person_made_is_announced_with_the_fields_the_record_starts_with_and_no_value(): void
    {
        $person = $this->app->make(PersonRepository::class)->create(new NewPerson(
            legalName: 'Sample Person Created',
            dateOfBirth: $this->fixture->bornYearsAgo(30),
            email: 'created-'.bin2hex(random_bytes(4)).'@example.org',
            postalAddress: new PostalAddress(['1 Sample Street'], 'Sample City', 'Sample Region', '00000', 'US'),
        ));

        [$about, $changed] = $this->only(HookName::PersonCreated, $person);
        $this->assertSame(['personId' => $person->public_id], $about);
        $this->assertSame(['displayName', 'legalName', 'dateOfBirth', 'postalAddress', 'email'], $changed);
        $this->assertCarriesNoValueOf($person);
    }

    public function test_a_change_is_announced_with_the_fields_that_changed_and_no_value(): void
    {
        $person = $this->fixture->person();
        $this->hooks->announced = [];

        $this->app->make(PersonRepository::class)->updateDetails($person, new UpdateDetailsRequest(changesPhone: true, phone: '+1 555 0100 2222'));

        [$about, $changed] = $this->only(HookName::PersonUpdated, $person);
        $this->assertSame(['personId' => $person->public_id], $about);
        $this->assertSame(['phone'], $changed);
        $this->assertStringNotContainsString('0100 2222', json_encode($this->hooks->announced, JSON_THROW_ON_ERROR));
    }

    public function test_a_merge_is_announced_with_the_fields_it_filled_on_the_record_kept_and_no_value(): void
    {
        $kept = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person Kept'));
        $merged = $this->fixture->personWithEveryDetail();
        $this->hooks->announced = [];

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        [$about, $changed] = $this->only(HookName::PersonMerged, $kept);
        $this->assertSame(['personId' => $kept->public_id, 'mergedPersonId' => $merged->public_id, 'signInAddressChangeId' => null], $about);
        $this->assertSame(['dateOfBirth', 'postalAddress', 'emergencyContact', 'contactPoints'], $changed);
        $this->assertCarriesNoValueOf($merged);
    }

    public function test_a_merge_that_fills_nothing_names_no_field(): void
    {
        $kept = $this->fixture->personWithEveryDetail();
        $merged = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person Merged'));
        $this->hooks->announced = [];

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame([], $this->only(HookName::PersonMerged, $kept)[1]);
    }

    public function test_a_changed_sign_in_address_names_the_message_address_too_where_it_became_one(): void
    {
        $signIns = $this->app->make(SignInAddressRepository::class);
        $withEmail = $this->fixture->person();
        $withoutEmail = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person Without Email'));
        $this->hooks->announced = [];

        $this->assertSame(SignInAddressResult::Changed, $signIns->changeOwnAddress($withEmail, 'signin-a-'.bin2hex(random_bytes(4)).'@example.org'));
        $this->assertSame(SignInAddressResult::Changed, $signIns->changeOwnAddress($withoutEmail, 'signin-b-'.bin2hex(random_bytes(4)).'@example.org'));

        [$about, $changed] = $this->only(HookName::SignInAddressChanged, $withEmail);
        $this->assertSame(['personId', 'contactPointId', 'signInAddressChangeId', 'idCheckId'], array_keys($about));
        $this->assertSame($signIns->findForPerson($withEmail)?->public_id, $about['contactPointId']);
        $this->assertSame(['signInAddress'], $changed);
        $this->assertSame(['signInAddress', 'email'], $this->only(HookName::SignInAddressChanged, $withoutEmail)[1]);
        $this->assertCarriesNoValueOf($withEmail);
        $this->assertStringNotContainsString('@example.org', json_encode($this->hooks->announced, JSON_THROW_ON_ERROR));
    }

    /**
     * The one hook of a name announced about a person, with the fields it names as changed, checked to
     * be ids alone with no plain fact.
     *
     * @param  HookName  $name  The hook.
     * @param  Person  $person  The person it names as `personId`.
     * @return array{0: array<string, string|int|bool|null>, 1: list<string>}
     */
    private function only(HookName $name, Person $person): array
    {
        $found = array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === $name && ($hook[1]['personId'] ?? null) === $person->public_id));
        $this->assertCount(1, $found);
        ['details' => $facts] = HookAnnouncement::split($found[0][1]);
        $this->assertSame([], $facts, 'A hook about a person carries ids and no fact.');

        return [$found[0][1], $found[0][2]];
    }

    /**
     * Assert that nothing announced so far carries the person's name, date of birth or address.
     *
     * @param  Person  $person  The person.
     */
    private function assertCarriesNoValueOf(Person $person): void
    {
        $announced = json_encode($this->hooks->announced, JSON_THROW_ON_ERROR);
        foreach (array_filter([$person->display_name, $person->date_of_birth, $person->postal_city]) as $value) {
            $this->assertStringNotContainsString((string) $value, $announced);
        }
    }
}
