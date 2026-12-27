<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Enums\AuditEntryType;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Services\Memberships\MembershipService;
use App\Support\ActedBy;
use App\Support\Api\PageRequest;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/** A page of a person's history follows every record of a person with hundreds of them (AUD-7). */
final class AuditReaderManyRecordsTest extends TestCase
{
    /** How many memberships the person with many records holds: past what one search once looked for. */
    private const int MANY = 260;

    public function test_a_page_about_a_person_with_hundreds_of_records_follows_every_record(): void
    {
        $many = $this->holderOf(self::MANY);

        $page = $this->page($many, AuditEntryType::Change, 5);
        $this->assertCount(5, $page->entries);
        $this->assertSame(0, $page->recordsNotFollowed);
    }

    /**
     * A new person who held some memberships, each with its paid period, one of them still.
     *
     * @param  int  $memberships  How many.
     */
    private function holderOf(int $memberships): Person
    {
        $actors = $this->app->make(ActorContext::class);
        $holder = $actors->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $service = $this->app->make(MembershipService::class);
        for ($n = 0; $n < $memberships; $n++) {
            $membership = $actors->actingAs(FakeActorContext::person(), fn (): Membership => $this->app->make(MembershipFixture::class)->inGoodStanding(null, $holder));
            // All but the first end yesterday: a person is covered by few memberships at once, and many over time.
            if ($n > 0) {
                $actors->actingAs(FakeActorContext::person(), fn (): mixed => $service->end($membership, null, 'Ended.', ActedBy::person($holder)));
            }
        }

        return $holder;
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
