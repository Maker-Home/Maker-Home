<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Roles;

use App\ApiClient\Area;
use App\ApiClient\CatalogueLevel;
use App\ApiClient\Permission;
use App\ApiClient\Relationship;
use App\Support\Admin\Roles\AgeBands;
use PHPUnit\Framework\TestCase;

/**
 * The age bands in words from the setting's lines, and the permissions a relationship under 18 gives.
 */
final class AgeBandsTest extends TestCase
{
    public function test_the_default_lines_read_as_three_bands(): void
    {
        $this->assertSame(['Under 16', '16 to 17', '18 and over'], AgeBands::of([0, 16, 18], [])->bands);
    }

    public function test_a_band_of_one_year_is_named_by_that_year(): void
    {
        $this->assertSame(['Under 16', '16', '17 and over'], AgeBands::of([0, 16, 17], [])->bands);
    }

    public function test_a_value_that_is_not_a_list_of_whole_numbers_draws_no_band(): void
    {
        $this->assertSame([], AgeBands::of(null, [])->bands);
        $this->assertSame([], AgeBands::of(['first' => 0], [])->bands);
        $this->assertSame([], AgeBands::of([0, '16'], [])->bands);
        $this->assertSame([], AgeBands::of([], [])->bands);
    }

    public function test_only_permissions_a_relationship_under_18_gives_are_listed_with_those_relationships(): void
    {
        $viewed = new Permission('members.person.view', '"r360748a1e51b31ab6b0f173e73432f31"', Area::Members, CatalogueLevel::View, [Relationship::Own, Relationship::Guardian, 'aRelationshipFromANewerServer'], [Relationship::Guardian], true, 'Read a record.');
        $own = new Permission('members.signIn.own', '"r7fcca4874660dd0ffdccb327d2a77189"', Area::Members, CatalogueLevel::View, [Relationship::Own], [], false, 'One\'s own sign-in.');

        $byAge = AgeBands::of([0, 18], [$viewed, $own])->byAge;

        $this->assertCount(1, $byAge);
        $this->assertSame($viewed, $byAge[0]['permission']);
        $this->assertSame([Relationship::Guardian], $byAge[0]['relationships']);
    }

    public function test_which_relationships_end_at_18_is_read_from_the_catalogue_and_never_worked_out_here(): void
    {
        $guardianForLife = new Permission('members.contact.view', '"r74c0f23686a7b1ac30a80c8cd91f707a"', Area::Members, CatalogueLevel::View, [Relationship::Own, Relationship::Guardian], [], true, 'Read contact points.');
        $newer = new Permission('events.registration.view', '"rd90bf9e3cbc6f8e71839e46641865353"', Area::Events, CatalogueLevel::View, [Relationship::Own, 'aNewerRelationship'], ['aNewerRelationship'], true, 'Read registrations.');

        $byAge = AgeBands::of([0, 18], [$guardianForLife, $newer])->byAge;

        $this->assertCount(1, $byAge, 'A guardian the catalogue does not end at 18 is not listed.');
        $this->assertSame($newer, $byAge[0]['permission']);
        $this->assertSame(['aNewerRelationship'], $byAge[0]['relationships']);
        $this->assertSame('aNewerRelationship', AgeBands::meaning('aNewerRelationship'));
        $this->assertSame('A guardian, for their child under 18', AgeBands::meaning(Relationship::Guardian));
    }
}
