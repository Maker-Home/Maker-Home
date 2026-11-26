<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Support\Api\PageRequest;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Psr\Log\LoggerInterface;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * What one read of a person's history costs is bounded (docs/design.md AUD-7, SEC-48): once more of
 * their records are found than the ceiling, the records that refer to them are not searched, and a
 * warning names the person, and the page says how many records were not followed; under the ceiling
 * every step is followed.
 */
final class AuditReaderCeilingTest extends TestCase
{
    public function test_past_the_ceiling_the_deeper_records_are_left_out_and_a_warning_names_the_person(): void
    {
        $holder = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $membership = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Membership => $this->app->make(MembershipFixture::class)->inGoodStanding(null, $holder));
        $period = (new MembershipPeriod)->newQuery()->where('membership_id', $membership->id)->firstOrFail();
        $this->assertInstanceOf(MembershipPeriod::class, $period);
        $bounded = new MemoryLogger;
        $open = new MemoryLogger;

        $within = $this->records($this->reader(1, $bounded), $holder);
        $whole = $this->records($this->reader(AuditReader::RECORD_CEILING, $open), $holder);

        $this->assertContains('membership '.$membership->public_id, $within, 'What names the person is found whatever the ceiling.');
        $this->assertNotContains('membershipPeriod '.$period->public_id, $within);
        $this->assertTrue($bounded->has('warning', "A person's history reached the ceiling of records followed"));
        $this->assertSame($holder->public_id, $bounded->entries()[0]['context']['personId'] ?? null);
        $this->assertContains('membershipPeriod '.$period->public_id, $whole);
        $this->assertSame([], $open->entries());
        $this->assertGreaterThan(0, $this->page($this->reader(1, new MemoryLogger), $holder)->recordsNotFollowed, 'The page says the history was cut short.');
        $this->assertSame(0, $this->page($this->reader(AuditReader::RECORD_CEILING, new MemoryLogger), $holder)->recordsNotFollowed);
    }

    /**
     * The reader with a ceiling and a log of the test's own.
     *
     * @param  int  $ceiling  The ceiling.
     * @param  LoggerInterface  $log  The log.
     */
    private function reader(int $ceiling, LoggerInterface $log): AuditReader
    {
        return $this->app->make(AuditReader::class, ['recordCeiling' => $ceiling, 'log' => $log]);
    }

    /**
     * The records of every entry about a person, as type and id.
     *
     * @param  AuditReader  $reader  The reader.
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function records(AuditReader $reader, Person $person): array
    {
        return array_values(array_unique(array_map(static fn (AuditEntryView $entry): string => $entry->recordType.' '.$entry->recordId, $this->page($reader, $person)->entries)));
    }

    /**
     * The first page of everything about a person.
     *
     * @param  AuditReader  $reader  The reader.
     * @param  Person  $person  The person.
     */
    private function page(AuditReader $reader, Person $person): AuditPage
    {
        $page = $reader->read(new AuditFilter(aboutPersonId: $person->public_id), new FixedAuditReadAllowance(false), new PageRequest(null, AuditReader::MAXIMUM_LIMIT));
        $this->assertInstanceOf(AuditPage::class, $page);

        return $page;
    }
}
