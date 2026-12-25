<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Roles;

use App\ApiClient\Area;
use App\ApiClient\Permission;
use App\ApiClient\Relationship;
use App\Support\Admin\Roles\AgeBands;
use PHPUnit\Framework\TestCase;

/**
 * The age bands in words from the setting's lines, and the permissions a relationship under 18 gives (PRM-9, PRM-10).
 */
final class AgeBandsTest extends TestCase
{
    public function test_the_default_lines_read_as_three_bands(): void
    {
        $this->assertSame(['Under 16', '16 to 17', '18 and over'], array_column(AgeBands::of([0, 16, 18], null, [])->bands, 'band'));
    }

    public function test_a_band_of_one_year_is_named_by_that_year(): void
    {
        $this->assertSame(['Under 16', '16', '17 and over'], array_column(AgeBands::of([0, 16, 17], null, [])->bands, 'band'));
    }

    public function test_each_band_reads_its_default_line_and_alone_where_it_has_none(): void
    {
        $bands = AgeBands::of([0, 16, 18], [(object) ['fromAge' => 0, 'line' => 'notAtAll'], (object) ['fromAge' => 16, 'line' => 'withGuardian'], (object) ['fromAge' => 12, 'line' => 'notAtAll']], [])->bands;

        $this->assertSame(['Not at all', 'With a guardian', 'Alone'], array_column($bands, 'line'));
        $this->assertSame([null, null, null], array_column(AgeBands::of([0, 16, 18], null, [])->bands, 'line'), 'Lines that could not be read are drawn as none.');
    }

    public function test_a_value_that_is_not_a_list_of_whole_numbers_draws_no_band(): void
    {
        $this->assertSame([], AgeBands::of(null, null, [])->bands);
        $this->assertSame([], AgeBands::of(['first' => 0], null, [])->bands);
        $this->assertSame([], AgeBands::of([0, '16'], null, [])->bands);
        $this->assertSame([], AgeBands::of([], null, [])->bands);
    }

    public function test_only_permissions_a_relationship_under_18_gives_are_listed_with_those_relationships(): void
    {
        $viewed = self::permission('members.person.mine.view', [Relationship::Guardian]);
        $own = self::permission('members.person.view', null);
        $byAge = AgeBands::of([0, 18], null, [$viewed, $own])->byAge;
        $this->assertCount(1, $byAge);
        $this->assertSame($viewed, $byAge[0]['permission']);
        $this->assertSame([Relationship::Guardian], $byAge[0]['relationships']);
    }

    public function test_which_relationships_end_at_18_is_read_from_the_catalogue_and_said_in_its_words(): void
    {
        $guardianForLife = self::permission('members.contact.mine.view', []);
        $newer = self::permission('events.registration.mine.view', ['aNewerRelationship']);
        $byAge = AgeBands::of([0, 18], null, [$guardianForLife, $newer])->byAge;
        $this->assertCount(1, $byAge, 'A relationship the catalogue does not end at 18 is not listed.');
        $this->assertSame($newer, $byAge[0]['permission']);
        $this->assertSame(['aNewerRelationship'], $byAge[0]['relationships']);
        $this->assertSame('aNewerRelationship', AgeBands::meaning('aNewerRelationship'));
        $this->assertSame(Relationship::Guardian->title(), AgeBands::meaning(Relationship::Guardian));
    }

    /**
     * A built-in permission of the catalogue as `listPermissions` answers it.
     *
     * @param  ?list<Relationship|string>  $under18  The relationships that give it only while a person is under 18.
     */
    private static function permission(string $key, ?array $under18): Permission
    {
        return new Permission($key, '"r360748a1e51b31ab6b0f173e73432f31"', Area::Members, 'people', null, 'view', null, 'View the record', null, 'Read a record.', null, null, null, true, null, null, null, $under18);
    }
}
