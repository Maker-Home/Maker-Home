<?php

declare(strict_types=1);

namespace Tests\Unit\Directory;

use App\Models\People\Person;
use App\Support\Directory\ListingChoices;
use App\Support\Directory\ShownEntry;
use App\Support\Directory\ShownField;
use PHPUnit\Framework\TestCase;

/**
 * A directory entry is found by the words it shows and no others, ignoring case (docs/design.md DIR-1,
 * DIR-3), and a person who never chose shows nothing.
 */
final class ShownEntryTest extends TestCase
{
    public function test_every_word_must_be_in_the_name_or_a_value_shown(): void
    {
        $person = new Person;
        $person->name = 'Sample Person';
        $entry = new ShownEntry($person, false, null, [new ShownField('skills', 'Skills', 'Laser cutting, Welding')], false);

        $this->assertTrue($entry->matches([]));
        $this->assertTrue($entry->matches(['sample', 'WELD']));
        $this->assertFalse($entry->matches(['sample', 'sewing']));
        $this->assertFalse((new ShownEntry($person, false, null, [], true))->matches(['laser']), 'A value not shown is not searched.');
    }

    public function test_a_person_who_never_chose_is_not_listed_and_shows_nothing(): void
    {
        $none = ListingChoices::none();

        $this->assertSame([false, false, false, false, []], [$none->listed, $none->showPhoto, $none->showEmail, $none->showCertifications, $none->shownFields]);
    }
}
