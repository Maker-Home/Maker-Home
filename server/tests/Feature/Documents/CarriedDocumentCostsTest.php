<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Areas\Area;
use App\Support\PeopleSets\PeopleSetChoice;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the documents a program and a certification carry cost a list (docs/design.md CNT-7, CNT-2, API-25): a
 * steward's list of documents, each written by them through a certification of an area inside theirs, and the
 * lists of programs and of certifications that carry documents for two audiences, cost the same statements for 3
 * records as for 30.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class CarriedDocumentCostsTest extends AttachedDocumentsTestCase
{
    public function test_a_steward_s_list_of_documents_costs_the_same_for_three_as_for_thirty(): void
    {
        $areas = $this->app->make(AreaFixture::class);
        $top = $areas->area('Shop');
        $inside = $this->stored(Area::class)->whereKey($areas->area('Bench', $top)->key)->sole();
        [, $steward] = $this->stewardOf(HoldingLimitType::Area, $top->id);
        // The database holds the documents of other tests, for everyone, which the steward reads too: this test's
        // own are not in the menu, as a steward's are, and titled alike to come first among those, so a page of as
        // many as it made holds these alone, in the order made.
        $title = '0000 0000 '.bin2hex(random_bytes(4));
        $ours = [];
        $write = function (int $count) use ($inside, $title, &$ours): void {
            for ($made = 0; $made < $count; $made++) {
                $document = $this->procedure(title: $title);
                $this->carriedBy($this->certificationIn($inside, $this->program()), [$document]);
                $ours[] = $document->public_id;
            }
        };
        $list = function (int $count) use ($steward, &$ours): TestResponse {
            $response = $this->callOperation('GET', '/api/v1/documents?inMenu=false&limit='.$count, headers: $steward)->assertStatus(200)
                ->assertJsonPath('items.*.yours.mayChange', array_fill(0, $count, true));
            $this->assertSame($ours, $response->json('items.*.id'));

            return $response;
        };
        $write(3);
        $list(3);
        $three = $this->statementsOf(static fn (): TestResponse => $list(3));
        $write(27);
        $thirty = $this->statementsOf(static fn (): TestResponse => $list(30));

        $this->assertSame($three, $thirty);
    }

    public function test_a_list_of_programs_and_one_of_certifications_with_documents_cost_the_same_for_three_as_for_thirty(): void
    {
        $audience = $this->certificationIn(null);
        [, $member] = $this->memberSignedIn(fn (): mixed => $this->fixture->inGoodStanding());
        [, $viewer] = $this->signedIn([Permission::CertificationsCertificationView]);
        // The database holds other tests' programs and certifications, which carry other documents: this test's own
        // carry a tag of its own in their names, and each list is searched for it, so its pages hold these alone.
        $tag = 'carried'.bin2hex(random_bytes(4));
        $ours = [];
        $make = function (int $count) use ($audience, $tag, &$ours): void {
            for ($made = 0; $made < $count; $made++) {
                $documents = [$this->procedure(), $this->procedure(self::holdersOf($audience)), $this->procedure(new PeopleSetChoice(PeopleSetKey::GoodStanding))];
                $program = $this->program($tag);
                $this->carriedByProgram($program, $documents);
                $ours[] = $program->public_id;
                $this->carriedBy($this->certificationIn(null, stem: $tag), $documents);
            }
        };
        $programs = fn (int $count): TestResponse => $this->callOperation('GET', '/api/v1/programs?limit=50&search='.$tag, headers: $member)->assertStatus(200)->assertJsonCount($count, 'items');
        $certifications = fn (int $count): TestResponse => $this->callOperation('GET', '/api/v1/certifications?limit=50&search='.$tag, headers: $viewer)->assertStatus(200)->assertJsonCount($count, 'items');
        $make(3);
        $programs(3);
        $certifications(3);
        $threePrograms = $this->statementsOf(static fn (): TestResponse => $programs(3));
        $threeCertifications = $this->statementsOf(static fn (): TestResponse => $certifications(3));
        $make(27);
        $thirtyPrograms = $this->statementsOf(static fn (): TestResponse => $programs(30));
        $thirtyCertifications = $this->statementsOf(static fn (): TestResponse => $certifications(30));

        $this->assertSame($threePrograms, $thirtyPrograms, 'The list of programs.');
        $this->assertSame($threeCertifications, $thirtyCertifications, 'The list of certifications.');
        $listed = (array) $programs(30)->json('items');
        $this->assertEqualsCanonicalizing($ours, array_map(static fn (mixed $program): mixed => is_array($program) ? $program['id'] ?? null : null, $listed));
        $given = array_map(static fn (mixed $program): int => is_array($program) && is_array($program['documents'] ?? null) ? count($program['documents']) : -1, $listed);
        $this->assertSame(array_fill(0, 30, 2), $given, 'A member reads the documents for everyone and for members of each program.');
    }

    /**
     * How many statements some work makes.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
