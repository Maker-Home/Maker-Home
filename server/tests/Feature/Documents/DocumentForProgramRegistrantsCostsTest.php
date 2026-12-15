<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentSearchSource;
use App\Services\Programs\Programs;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchResult;
use App\Support\Sessions\ProgramDetails;
use Database\Fixtures\DocumentFixture;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * What documents for the people registered for a session of their program cost a page (docs/design.md CNT-1, CNT-2,
 * API-25): the list of a program's documents, search, and a list of programs with the documents each carries cost
 * the same statements for three such documents as for many, for a person who reads them and for one who does not.
 * A program carries twenty documents at most, so its list is held at three against twenty; search and the list of
 * programs at three against thirty.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class DocumentForProgramRegistrantsCostsTest extends RegistrationsTestCase
{
    public function test_the_list_of_a_program_s_documents_costs_the_same_for_three_as_for_twenty(): void
    {
        $program = $this->ground->membersProgram($this->money(2500));
        $reader = $this->registeredFor($program);
        [, $asReader] = $this->signedIn(person: $reader);
        [, $asOutsider] = $this->signedIn(person: $this->member(null));
        $documents = [];
        $list = function (array $headers, int $count) use ($program, &$documents): TestResponse {
            $response = $this->callOperation('GET', '/api/v1/documents?limit=50&programId='.$program->id, headers: $headers)->assertStatus(200)->assertJsonCount($count, 'items');
            $this->assertSame($count === 0 ? [] : array_map(static fn (Document $document): string => $document->public_id, $documents), $response->json('items.*.id') ?? []);

            return $response;
        };
        $documents = $this->handouts(3);
        $this->carriedBy($program, $documents);
        $list($asReader, 3);
        $three = [$this->statementsOf(static fn (): TestResponse => $list($asReader, 3)), $this->statementsOf(static fn (): TestResponse => $list($asOutsider, 0))];
        $documents = [...$documents, ...$this->handouts(17)];
        $this->carriedBy($program, $documents);
        $twenty = [$this->statementsOf(static fn (): TestResponse => $list($asReader, 20)), $this->statementsOf(static fn (): TestResponse => $list($asOutsider, 0))];

        $this->assertSame($three, $twenty);
    }

    public function test_search_costs_the_same_for_three_as_for_thirty(): void
    {
        $first = $this->ground->membersProgram($this->money(2500));
        $second = $this->ground->membersProgram($this->money(2500));
        $reader = $this->registeredFor($first);
        $outsider = $this->people->withSignIn();
        $search = $this->app->make(DocumentSearchSource::class);
        $documents = [];
        $lines = function (Person $person) use ($search, &$documents): int {
            $caller = $this->callers->caller($person);

            return $this->statementsOf(function () use ($search, $caller, &$documents): void {
                $this->assertNotNull($search->getQuery($caller, 'handout', 50, 0));
                $search->listLines($caller, array_map(static fn (Document $document): SearchHit => new SearchHit($document->public_id), $documents));
            });
        };
        // Some of each count are read and some not, so each page asks both ways.
        $documents = $this->handouts(3);
        $this->carriedBy($first, array_slice($documents, 0, 2));
        $this->carriedBy($second, array_slice($documents, 2));
        $lines($reader);
        $three = [$lines($reader), $lines($outsider)];
        $more = $this->handouts(27);
        $this->carriedBy($first, [...array_slice($documents, 0, 2), ...array_slice($more, 0, 8)]);
        $this->carriedBy($second, [...array_slice($documents, 2), ...array_slice($more, 8)]);
        $documents = [...$documents, ...$more];
        $thirty = [$lines($reader), $lines($outsider)];

        $this->assertSame($three, $thirty);
        $read = array_map(static fn (SearchResult $line): string => $line->id, $search->listLines($this->callers->caller($reader), array_map(static fn (Document $document): SearchHit => new SearchHit($document->public_id), $documents)));
        $this->assertCount(10, $read, 'The reader reads those of the program they are registered for.');
    }

    public function test_a_list_of_programs_with_their_documents_costs_the_same_for_three_as_for_thirty(): void
    {
        // The database holds other tests' programs: this test's own carry a tag of its own in their names, and the
        // list is searched for it, so its pages hold these alone.
        $tag = 'registrants'.bin2hex(random_bytes(4));
        $programs = [];
        $make = function (int $count) use ($tag, &$programs): void {
            for ($made = 0; $made < $count; $made++) {
                $program = $this->app->make(ProgramFixture::class)->forMembers(memberPrice: 2500, stem: $tag);
                $this->carriedBy($this->getDetails($program), $this->handouts(1));
                $programs[] = $program;
            }
        };
        $make(3);
        $reader = $this->registeredFor($this->getDetails($programs[0]));
        [, $asReader] = $this->signedIn(person: $reader);
        // A member registered for none of them: the programs are for members.
        [, $asOutsider] = $this->signedIn(person: $this->member(null));
        $list = fn (array $headers, int $count): TestResponse => $this->callOperation('GET', '/api/v1/programs?limit=50&search='.$tag, headers: $headers)->assertStatus(200)->assertJsonCount($count, 'items');
        $list($asReader, 3);
        $three = [$this->statementsOf(static fn (): TestResponse => $list($asReader, 3)), $this->statementsOf(static fn (): TestResponse => $list($asOutsider, 3))];
        $make(27);
        $thirty = [$this->statementsOf(static fn (): TestResponse => $list($asReader, 30)), $this->statementsOf(static fn (): TestResponse => $list($asOutsider, 30))];

        $this->assertSame($three, $thirty);
        $given = array_map(static fn (mixed $program): int => is_array($program) && is_array($program['documents'] ?? null) ? count($program['documents']) : -1, (array) $list($asReader, 30)->json('items'));
        $this->assertSame(1, array_sum($given), 'The reader is given the document of the program they are registered for alone.');
    }

    /**
     * A member registered by an admin, at no charge, for a session of a program.
     *
     * @param  ProgramDetails  $program  The program.
     */
    private function registeredFor(ProgramDetails $program): Person
    {
        $member = $this->member(null);
        $this->registrations->byAdmin($this->sessions->membersClass($this->ground->area(), $this->category, $program, $this->at(10)), $member, $this->people->withSignIn());

        return $member;
    }

    /**
     * Documents for the people registered for a session of their program, each titled as a handout.
     *
     * @param  int  $count  How many.
     * @return list<Document>
     */
    private function handouts(int $count): array
    {
        $made = [];
        for ($at = 0; $at < $count; $at++) {
            $made[] = $this->app->make(DocumentFixture::class)->document(new PeopleSetChoice(PeopleSetKey::ProgramRegistrants), 'The handout.');
        }

        return $made;
    }

    /**
     * Set a program's documents whole, past the operations.
     *
     * @param  ProgramDetails  $details  The program.
     * @param  list<Document>  $documents  Its documents, in order.
     */
    private function carriedBy(ProgramDetails $details, array $documents): void
    {
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);
        $this->assertNull(DB::transaction(fn (): mixed => $this->app->make(AttachedDocuments::class)->setOnProgram($program, $documents)));
    }

    /**
     * What the programs part knows of a program.
     *
     * @param  Program  $program  The program.
     */
    private function getDetails(Program $program): ProgramDetails
    {
        $details = $this->app->make(Programs::class)->find($program->public_id);
        $this->assertInstanceOf(ProgramDetails::class, $details);

        return $details;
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
