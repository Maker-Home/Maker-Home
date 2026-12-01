<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Models\People\Person;
use App\Services\People\PersonListing;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;

/**
 * Finding the people a person looks like has a fixed cost (docs/design.md MEM-14, R604): a page of the
 * list runs as many statements for a person with three contact points as for one with thirty, since the
 * addresses and the phone keys are each asked in one statement and the names in one batch.
 */
final class PossibleDuplicatesCostTest extends PeopleOperationsTestCase
{
    /**
     * The next phone number's last digits. The numbers are of a range no other test or sample uses, so no
     * one else in the run's database looks like the person: a look-alike found would add the statements
     * that read it to one page and not the other.
     */
    private int $phones = 0;

    public function test_a_page_of_a_persons_look_alikes_costs_the_same_with_four_contact_points_and_thirty(): void
    {
        $kept = $this->contactable();
        $caller = $this->readyCaller($kept);
        $this->merge($kept, 1);
        $this->assertSame(4, $this->pointsOf($kept), 'Their own email and phone, and the email and phone of one merged in.');
        $four = $this->statementsOf(fn (): mixed => $this->page($kept, $caller));
        $this->merge($kept, 13);
        $this->assertSame(30, $this->pointsOf($kept));

        $thirty = $this->statementsOf(fn (): mixed => $this->page($kept, $caller));

        $this->assertSame($four, $thirty);
        $this->assertGreaterThan(0, $thirty, 'The page was measured.');
    }

    /**
     * The first page of a person's look-alikes, read as the list's operation reads it.
     *
     * @param  Person  $person  Whom they look like.
     * @param  Caller  $caller  Who calls.
     */
    private function page(Person $person, Caller $caller): mixed
    {
        $mentions = $this->app->make(PersonMentions::class);

        return $this->app->make(PersonListing::class)->duplicates($person, new PageRequest(null, 10), static fn (array $people): array => $mentions->givenAmong($people, $caller));
    }

    /**
     * An admin who may see everything, with what the permission function reads of them read once, as
     * the layer has read it by the time the list's controller runs.
     *
     * @param  Person  $person  The person the call is about.
     */
    private function readyCaller(Person $person): Caller
    {
        $admin = $this->admin();
        $caller = $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($admin));
        $this->app->make(PermissionAnswer::class)->visibleClasses($caller, $person->publicId());

        return $caller;
    }

    /**
     * A person with an email address and a phone number of their own.
     */
    private function contactable(): Person
    {
        return $this->asSomeone(fn (): Person => $this->app->make(PersonRecords::class)->create(new NewPerson(
            legalName: 'Sample Kept '.$this->ids->next()->value,
            email: 'kept-'.$this->ids->next()->value.'@example.org',
            phone: '+1 727 555 '.str_pad((string) $this->phones++, 4, '0', STR_PAD_LEFT),
        )));
    }

    /**
     * Merge people with an email address and a phone number each into a person, so their contact points
     * move to them.
     *
     * @param  Person  $kept  The person kept.
     * @param  int  $count  How many are merged in.
     */
    private function merge(Person $kept, int $count): void
    {
        $merger = $this->app->make(PersonMerger::class);
        for ($made = 0; $made < $count; $made++) {
            $merged = $this->contactable();
            $result = $this->asSomeone(fn (): Person|Refusal => $merger->merge($kept, $merged));
            $this->assertInstanceOf(Person::class, $result);
        }
    }

    /**
     * How many contact points a person has.
     *
     * @param  Person  $person  The person.
     */
    private function pointsOf(Person $person): int
    {
        return count($this->app->make(PersonRecords::class)->contactPoints($person));
    }

    /**
     * How many statements a piece of work ran.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }
}
