<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Enums\AuditEntryType;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Support\Api\PageRequest;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * What one page of a person's history costs does not grow with their records (docs/design.md R583,
 * AUD-7): a page about a person with hundreds of records is read in as many statements as a page about
 * a person with a few, since each search for the records that refer to theirs is one statement however
 * many records it looks for.
 */
final class AuditReaderCostTest extends TestCase
{
    /** How many memberships the person with many records holds: past what one search once looked for. */
    private const int MANY = 260;

    /** The page read: the newest entries, which for both people are of their newest membership, so the page itself is the same work. */
    private const int PAGE = 3;

    public function test_a_page_about_a_person_with_hundreds_of_records_takes_as_many_statements_as_one_with_a_few(): void
    {
        $few = $this->holderOf(2);
        $many = $this->holderOf(self::MANY);

        $forFew = $this->statementsOf($few);
        $forMany = $this->statementsOf($many);

        $this->assertSame($forFew, $forMany);
        $this->assertLessThanOrEqual(12, $forMany, 'A page is a handful of statements.');
        $page = $this->page($many, AuditEntryType::Change, 5);
        $this->assertCount(5, $page->entries);
        $this->assertSame(0, $page->recordsNotFollowed);
    }

    /**
     * A new person holding some memberships, each with its paid period.
     *
     * @param  int  $memberships  How many.
     */
    private function holderOf(int $memberships): Person
    {
        $actors = $this->app->make(ActorContext::class);
        $holder = $actors->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        for ($n = 0; $n < $memberships; $n++) {
            $actors->actingAs(FakeActorContext::person(), fn (): Membership => $this->app->make(MembershipFixture::class)->inGoodStanding(null, $holder));
        }

        return $holder;
    }

    /**
     * How many statements the first page of everything about a person takes.
     *
     * @param  Person  $person  The person.
     */
    private function statementsOf(Person $person): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->page($person, null, self::PAGE);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * The first page of the entries about a person.
     *
     * @param  Person  $person  The person.
     * @param  ?AuditEntryType  $type  Of one type only, or of every type.
     * @param  int  $limit  The page size.
     */
    private function page(Person $person, ?AuditEntryType $type, int $limit): AuditPage
    {
        $page = $this->app->make(AuditReader::class)->read(new AuditFilter(type: $type, aboutPersonId: $person->public_id), new FixedAuditReadAllowance(false), new PageRequest(null, $limit));
        $this->assertInstanceOf(AuditPage::class, $page);

        return $page;
    }
}
