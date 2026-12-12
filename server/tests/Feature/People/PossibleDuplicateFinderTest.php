<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\PossibleDuplicates;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\People\DuplicateReason;
use App\Support\People\NewPerson;
use App\Support\People\PossibleDuplicate;
use App\Support\People\PostalAddress;
use App\Support\People\UpdateDetailsRequest;

/**
 * Likely duplicates are found by name and date of birth, email, phone and postal address, and only
 * answered, never acted on (docs/design.md MEM-14).
 */
final class PossibleDuplicateFinderTest extends PeopleTestCase
{
    private PossibleDuplicates $duplicates;

    private PersonRepository $people;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->duplicates = $this->app->make(PossibleDuplicates::class);
        $this->people = $this->app->make(PersonRepository::class);
    }

    public function test_the_same_name_and_date_of_birth_is_a_duplicate_whatever_the_case(): void
    {
        $name = 'Duplicate Name '.bin2hex(random_bytes(4));
        $born = $this->fifteenth()->startOfDay()->subYears(46);
        $first = $this->people->create(new NewPerson($name, $born));
        $second = $this->people->create(new NewPerson(' '.strtoupper($name).' ', $born));
        $this->people->create(new NewPerson($name, $born->addDay()));
        $this->people->create(new NewPerson($name));

        $this->assertEquals([new PossibleDuplicate($this->fresh($first), [DuplicateReason::NameAndDateOfBirth])], $this->reread($this->duplicates->list($second)));
    }

    public function test_either_name_of_one_matches_either_name_of_the_other(): void
    {
        $tag = bin2hex(random_bytes(4));
        $born = $this->fifteenth()->startOfDay()->subYears(39);
        $person = $this->people->create(new NewPerson("Legal One {$tag}", $born, displayName: "Shown One {$tag}"));
        $byLegal = $this->people->create(new NewPerson("Other {$tag}", $born, displayName: "legal one {$tag}"));
        $byShown = $this->people->create(new NewPerson("Shown One {$tag}", $born));
        $this->people->create(new NewPerson("Nobody Alike {$tag}", $born, displayName: "Not Either {$tag}"));

        $found = array_map(static fn (PossibleDuplicate $duplicate): int => $duplicate->person->id, $this->duplicates->list($person));
        sort($found);

        $this->assertSame([$byLegal->id, $byShown->id], $found, 'A display name matches a legal name, and a legal name a display name.');
    }

    public function test_an_email_address_in_common_is_a_duplicate_whatever_the_case(): void
    {
        $address = 'shared-'.bin2hex(random_bytes(4)).'@example.org';
        $first = $this->people->create(new NewPerson('First Person', email: $address));
        $second = $this->people->create(new NewPerson('Second Person', email: strtoupper($address)));

        $this->assertSame([[$first->id, [DuplicateReason::Email]]], $this->summary($this->duplicates->list($second)));
    }

    public function test_an_address_nobody_confirmed_never_matches_another_person_s_sign_in_address(): void
    {
        $address = 'claimed-'.bin2hex(random_bytes(4)).'@example.org';
        $typed = $this->people->create(new NewPerson('Typed Person', email: $address));
        $owner = $this->people->create(new NewPerson('Owner Person'));
        $this->app->make(SignInAddressRepository::class)->changeOwnAddress($owner, strtoupper($address));

        $this->assertSame([], $this->summary($this->duplicates->list($owner)), 'Typing someone\'s sign-in address does not put a person among their duplicates.');
        $this->assertSame([], $this->summary($this->duplicates->list($typed)));
    }

    public function test_a_confirmed_address_matches_another_person_s_sign_in_address(): void
    {
        $address = 'former-'.bin2hex(random_bytes(4)).'@example.org';
        $signIns = $this->app->make(SignInAddressRepository::class);
        $first = $this->people->create(new NewPerson('First Person'));
        $signIns->changeOwnAddress($first, 'later-'.bin2hex(random_bytes(4)).'@example.org');
        // A change of the sign-in address takes the old point with it (MEM-21), so the address is kept as a separate, confirmed one.
        $this->people->updateDetails($first, new UpdateDetailsRequest(changesEmail: true, email: $address));
        $this->assertTrue($this->people->confirmEmail($first, $address));
        $second = $this->people->create(new NewPerson('Second Person'));
        $signIns->changeOwnAddress($second, $address);

        $this->assertSame([[$first->id, [DuplicateReason::Email]]], $this->summary($this->duplicates->list($second)));
    }

    public function test_a_phone_number_in_common_is_compared_by_its_digits(): void
    {
        $digits = (string) random_int(1000000, 9999999);
        $first = $this->people->create(new NewPerson('First Phone', phone: '+1 ('.substr($digits, 0, 3).') '.substr($digits, 3)));
        $second = $this->people->create(new NewPerson('Second Phone', phone: '1'.$digits));
        $this->people->create(new NewPerson('Short Phone', phone: '12'));
        $short = $this->people->create(new NewPerson('Other Short Phone', phone: '1-2'));

        $this->assertSame([[$first->id, [DuplicateReason::Phone]]], $this->summary($this->duplicates->list($second)));
        $this->assertSame([], $this->duplicates->list($short));
    }

    public function test_a_phone_number_with_and_without_its_country_code_is_one_phone(): void
    {
        $national = (string) random_int(2000000000, 9999999999);
        $atTheDoor = $this->people->create(new NewPerson('Door Phone', phone: substr($national, 0, 3).'-'.substr($national, 3, 3).'-'.substr($national, 6)));
        $imported = $this->people->create(new NewPerson('Imported Phone', phone: '+1 '.substr($national, 0, 3).' '.substr($national, 3, 3).' '.substr($national, 6)));
        $abroad = $this->people->create(new NewPerson('Abroad Phone', phone: '+44 '.$national));
        $other = $this->people->create(new NewPerson('Other Phone', phone: '1'.substr($national, 0, 9)));

        $this->assertEqualsCanonicalizing([$imported->id, $abroad->id], array_map(static fn (array $row): int => $row[0], $this->summary($this->duplicates->list($atTheDoor))));
        $this->assertEqualsCanonicalizing([$atTheDoor->id, $abroad->id], array_map(static fn (array $row): int => $row[0], $this->summary($this->duplicates->list($imported))));
        $this->assertSame([], $this->duplicates->list($other));
    }

    public function test_the_same_first_line_and_postal_code_is_a_duplicate(): void
    {
        $line = bin2hex(random_bytes(4)).' Long Road';
        $first = $this->people->create(new NewPerson('First Address', postalAddress: new PostalAddress([$line], 'Town', 'Region', 'AB1 2CD', 'GB')));
        $second = $this->people->create(new NewPerson('Second Address', postalAddress: new PostalAddress([strtoupper($line), 'Flat 2'], 'Town', 'Region', 'ab12cd', 'GB')));

        $this->assertSame([[$first->id, [DuplicateReason::PostalAddress]]], $this->summary($this->duplicates->list($second)));
    }

    public function test_every_reason_is_given_once_and_a_merged_person_is_never_a_candidate(): void
    {
        $name = 'All Reasons '.bin2hex(random_bytes(4));
        $address = 'all-'.bin2hex(random_bytes(4)).'@example.org';
        $born = $this->fifteenth()->startOfDay()->subYears(56);
        $first = $this->people->create(new NewPerson($name, $born, $address));
        $second = $this->people->create(new NewPerson($name, $born, strtoupper($address)));
        $third = $this->people->create(new NewPerson($name, $born));

        $this->assertSame([[$first->id, [DuplicateReason::NameAndDateOfBirth, DuplicateReason::Email]], [$third->id, [DuplicateReason::NameAndDateOfBirth]]], $this->summary($this->duplicates->list($second)));

        $this->app->make(PersonMerger::class)->merge($second, $first);
        $this->assertSame([[$third->id, [DuplicateReason::NameAndDateOfBirth]]], $this->summary($this->duplicates->list($this->fresh($second))));
    }

    public function test_finding_duplicates_writes_nothing(): void
    {
        $person = $this->fixture->personWithEveryDetail();
        $this->hooks->announced = [];

        $this->duplicates->list($person);

        $this->assertSame([], $this->hooks->announced);
    }

    /**
     * Each candidate as its row key and reasons.
     *
     * @param  list<PossibleDuplicate>  $candidates  The candidates.
     * @return list<array{int, list<DuplicateReason>}>
     */
    private function summary(array $candidates): array
    {
        return array_map(static fn (PossibleDuplicate $candidate): array => [$candidate->person->id, $candidate->reasons], $candidates);
    }

    /**
     * The candidates with each person read again, so they compare with a fresh read.
     *
     * @param  list<PossibleDuplicate>  $candidates  The candidates.
     * @return list<PossibleDuplicate>
     */
    private function reread(array $candidates): array
    {
        return array_map(fn (PossibleDuplicate $candidate): PossibleDuplicate => new PossibleDuplicate($this->fresh($candidate->person), $candidate->reasons), $candidates);
    }
}
