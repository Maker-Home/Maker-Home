<?php

declare(strict_types=1);

namespace Tests\Unit\People;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\People\Person;
use App\Support\CarbonClock;
use App\Support\People\AgeBand;
use App\Support\People\PersonMerge;
use App\Support\People\PersonReferenceHolders;
use App\Support\People\PostalAddress;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The people part's values: an age band, a postal address, a person's details and the holders of references.
 */
final class PeopleValuesTest extends TestCase
{
    public function test_an_age_band_holds_its_first_age_and_not_its_last(): void
    {
        $band = new AgeBand(16, 18);

        $this->assertFalse($band->contains(15));
        $this->assertTrue($band->contains(16));
        $this->assertTrue($band->contains(17));
        $this->assertFalse($band->contains(18));
        $this->assertTrue((new AgeBand(18, null))->contains(120));
    }

    public function test_an_empty_band_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AgeBand(18, 18);
    }

    public function test_a_postal_address_has_one_to_three_lines(): void
    {
        foreach ([[], ['a', 'b', 'c', 'd']] as $lines) {
            try {
                new PostalAddress($lines, 'City', 'Region', '00000', 'US');
                $this->fail(count($lines).' lines were taken.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_person_reads_back_their_details_from_their_columns(): void
    {
        $day = (new CarbonClock)->now()->subYears(25)->format('Y-m-d');
        $person = new Person([
            'name' => 'Read Back', 'date_of_birth' => $day,
            'postal_line_1' => 'One', 'postal_line_3' => 'Three', 'postal_city' => 'City', 'postal_region' => 'Region', 'postal_code' => '00000', 'postal_country' => 'US',
            'emergency_contact_name' => 'Contact', 'emergency_contact_phone' => '555',
        ]);

        $this->assertSame($day, $person->dateOfBirth()?->format('Y-m-d'));
        $this->assertSame(['One', 'Three'], $person->postalAddress()?->lines);
        $this->assertNull($person->emergencyContact()?->relationship);
        $this->assertFalse($person->isMerged());
        $this->assertNull((new Person(['name' => 'Bare']))->postalAddress());
    }

    public function test_holders_are_made_once_in_the_order_registered_and_none_is_added_after(): void
    {
        $holders = new PersonReferenceHolders;
        $made = 0;
        $first = $this->holder();
        $second = $this->holder();
        $holders->register(static function () use ($first, &$made): PersonReferenceHolder {
            $made++;

            return $first;
        });
        $holders->register(static fn (): PersonReferenceHolder => $second);

        $all = $holders->all();
        $this->assertSame([spl_object_id($first), spl_object_id($second)], array_map(spl_object_id(...), $all));
        $this->assertSame(array_map(spl_object_id(...), $all), array_map(spl_object_id(...), $holders->all()));
        $this->assertSame(1, $made);
        $this->expectException(\LogicException::class);
        $holders->register(static fn (): PersonReferenceHolder => $first);
    }

    /**
     * A holder that holds nothing.
     */
    private function holder(): PersonReferenceHolder
    {
        return new class implements PersonReferenceHolder
        {
            /**
             * Never refuses.
             *
             * @param  PersonMerge  $merge  The merge.
             */
            #[\Override]
            public function checkMerge(PersonMerge $merge): ?Refusal
            {
                return null;
            }

            /**
             * Moves nothing.
             *
             * @param  PersonMerge  $merge  The merge.
             */
            #[\Override]
            public function moveReferences(PersonMerge $merge): void {}
        };
    }
}
