<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\Certifications\CertificationGrants;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Documents\DocumentBook;
use App\Services\Documents\DocumentSearchSource;
use App\Services\MailingLists\MailingListRecipients;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Certifications\CertificationFacts;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchResult;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\MailingListFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A document for the holders of a certification is read while the certification can still be renewed
 * (docs/design.md CNT-7, CNT-1, CERT-6, CERT-7): by a holder whose holding is current, due for renewal or
 * expired inside the time to renew, to its last day, and by nobody once it has lapsed or been revoked, nor by
 * one who never held it or holds another. Each is asked through the read, the read of a file, the list and
 * search, with the clock stopped, and its days turn at the organization's midnight. A holding granted again
 * after a lapse reads again, a renewed one reads throughout, and one revoked while expired stops at once. The
 * list costs the same however many such documents there are. The same set on a mailing list keeps current or
 * due for renewal alone.
 */
final class DocumentForCertificationHoldersTest extends DocumentsTestCase
{
    /** How many days a period of the certification lasts. */
    private const int VALIDITY_DAYS = 30;

    /** How many days before a period ends renewal opens. */
    private const int RENEWAL_OPENS_DAYS = 5;

    /** How many days after a period ends it can still be renewed. */
    private const int RENEWABLE_DAYS = 10;

    /** Whether each holder reads the document, by how their holding stands. */
    private const array READS = [
        'current' => true,
        'dueForRenewal' => true,
        'expired' => true,
        'lastRenewableDay' => true,
        'lapsed' => false,
        'revoked' => false,
        'neverHeld' => false,
        'holdsAnother' => false,
    ];

    /** The statements one call of the list costs a holder, whatever the documents for the holders number. */
    private const int LIST_STATEMENTS = 24;

    /** An organization's time zone behind the server's clock. */
    private const string ZONE_BEHIND_UTC = 'Pacific/Honolulu';

    /** The moment the clock is stopped at, noon of the test's day. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now()->setTime(12, 0);
        $this->travelTo($this->now);
    }

    public function test_a_holder_reads_the_document_while_the_certification_can_be_renewed_and_nobody_else_does(): void
    {
        $certification = $this->certification();
        $another = $this->certification();
        $set = new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id);
        $document = $this->documents->document($set, 'The procedure.');
        [$file] = $this->documents->file($document);
        $callers = $this->holders($certification, $another);
        $search = $this->app->make(DocumentSearchSource::class);

        foreach (self::READS as $case => $reads) {
            [$person, $headers] = $callers[$case];
            $read = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $headers);
            $readFile = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id, headers: $headers);
            if ($reads) {
                $read->assertStatus(200)->assertJsonPath('body', 'The procedure.');
                $readFile->assertStatus(200);
            } else {
                $read->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes')->assertJsonPath('error.audience.set', 'certificationHolders');
                $this->assertStringContainsString('the holders of the certification '.$certification->name, (string) $read->json('error.message'), $case);
                $read->assertJsonPath('error.audience.recordId', $certification->public_id);
                $readFile->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
            }
            $this->assertSame($reads, in_array($document->public_id, $this->listed($headers), true), "{$case}: the list.");
            $caller = $this->callers->caller($person);
            $this->assertSame($reads, in_array('certificationHolders/'.$certification->public_id, $this->audiencesAsked($search, $caller), true), "{$case}: the search asks the audience.");
            $this->assertSame($reads ? [$document->public_id] : [], array_map(static fn (SearchResult $line): string => $line->id, $search->lines($caller, [new SearchHit($document->public_id)])), "{$case}: the search's lines.");
        }
    }

    public function test_the_same_set_on_a_mailing_list_keeps_current_or_due_for_renewal_alone(): void
    {
        $certification = $this->certification();
        $set = new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id);
        $callers = $this->holders($certification, $this->certification());
        $sets = $this->app->make(PeopleSets::class);
        $keys = static fn (array $people): array => array_map(static fn (Person $person): int => $person->id, $people);
        $key = static fn (string $case): int => $callers[$case][0]->id;
        $list = $this->app->make(MailingListFixture::class)->computed($set);

        $this->assertEqualsCanonicalizing([$key('current'), $key('dueForRenewal')], $keys($this->app->make(MailingListRecipients::class)->peopleOf([$list])), 'A mailing list follows the holdings that count.');
        $this->assertEqualsCanonicalizing([$key('current'), $key('dueForRenewal'), $key('expired'), $key('lastRenewableDay')], $keys($sets->peopleWhileRenewable($set)), 'A document follows the holdings that can be renewed.');
        $now = $this->now->toDateTimeImmutable();
        $this->assertSame([false, true], [$sets->contains($set, $callers['expired'][0], $now), $sets->containsWhileRenewable($set, $callers['expired'][0], $now)]);
    }

    public function test_the_list_of_documents_for_a_certification_s_holders_costs_the_same_for_five_as_for_fifty(): void
    {
        $certification = $this->certification();
        [$holder, $headers] = $this->signedIn();
        $this->grant($holder, $certification);
        $set = new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id);
        $tag = bin2hex(random_bytes(4));
        $make = function (int $count) use ($tag, $set): void {
            for ($made = 0; $made < $count; $made++) {
                // Not in the menu, and titled to come first among the documents not in it that the other tests
                // leave in the shared database, so a page of as many as there are holds these alone.
                $this->app->make(DocumentBook::class)->create(new DocumentWriting(str_repeat('0', 40)." {$tag} ".$this->ids->next()->value, ''), $set, false, ActedBy::system());
            }
        };
        $make(5);
        // A first call warms what every later call has.
        $this->listCall($headers, 5);
        $five = $this->statementsOf(fn (): TestResponse => $this->listCall($headers, 5));
        $make(45);
        $fifty = $this->statementsOf(fn (): TestResponse => $this->listCall($headers, 50));

        $this->assertSame([self::LIST_STATEMENTS, self::LIST_STATEMENTS], [$five, $fifty]);
    }

    public function test_a_holding_granted_again_after_it_lapsed_reads_the_document_again(): void
    {
        $certification = $this->certification();
        [$document, $person, $headers] = $this->documentAndHolder($certification, self::VALIDITY_DAYS + self::RENEWABLE_DAYS);
        $this->assertFalse($this->reads($document, $headers), 'Lapsed, it is not read.');

        $this->grant($person, $certification);

        $this->assertTrue($this->reads($document, $headers), 'Granted again, it is read.');
    }

    public function test_an_expired_holding_renewed_reads_the_document_throughout(): void
    {
        $certification = $this->certification();
        [$document, $person, $headers] = $this->documentAndHolder($certification, self::VALIDITY_DAYS + 3);
        $this->assertTrue($this->reads($document, $headers), 'Expired, it is read.');

        $this->grant($person, $certification);
        $this->assertTrue($this->reads($document, $headers), 'Renewed, it is read.');
        // The day the old period would have lapsed, the renewed one is inside its own.
        $this->travelTo($this->now->addDays(self::RENEWABLE_DAYS - 3 + 1));
        $this->assertTrue($this->reads($document, $headers), 'Past the old period\'s last renewable day, it is still read.');
    }

    public function test_an_expired_holding_revoked_stops_reading_the_document_at_once(): void
    {
        $certification = $this->certification();
        [$document, $person, $headers] = $this->documentAndHolder($certification, self::VALIDITY_DAYS + 3);
        $this->assertTrue($this->reads($document, $headers), 'Expired, it is read.');

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole();
        DB::transaction(fn (): CertificationHolding => $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Unsafe at the machine.'));

        $this->assertFalse($this->reads($document, $headers), 'Revoked, it is not read.');
    }

    public function test_the_last_renewable_day_and_the_first_lapsed_day_turn_at_the_organization_s_midnight(): void
    {
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, self::ZONE_BEHIND_UTC);
        $zone = new \DateTimeZone(self::ZONE_BEHIND_UTC);
        $granted = CarbonImmutable::now($zone)->setTime(12, 0);
        $this->travelTo($granted);
        $certification = $this->certification();
        [$person] = $this->signedIn();
        $this->grant($person, $certification);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id));
        $lapses = $granted->addDays(self::VALIDITY_DAYS + self::RENEWABLE_DAYS)->setTime(0, 0);

        // A minute before the organization's midnight it is already the next day on the server's clock.
        $this->travelTo($lapses->subMinute());
        $this->assertNotSame($lapses->subMinute()->format('Y-m-d'), $lapses->subMinute()->utc()->format('Y-m-d'));
        // Signed in afresh at each moment, since a sign-in does not last the weeks between.
        $this->assertTrue($this->reads($document, $this->signedIn(person: $person)[1]), 'The last renewable day, to its last minute in the organization\'s time.');
        $this->travelTo($lapses);
        $this->assertFalse($this->reads($document, $this->signedIn(person: $person)[1]), 'The first lapsed day, from its midnight in the organization\'s time.');
    }

    /**
     * A document for the holders of a certification, and a person signed in who was granted it some days ago.
     *
     * @param  Certification  $certification  The certification.
     * @param  int  $grantedDaysAgo  How many days before now it was granted.
     * @return array{0: Document, 1: Person, 2: array<string, string>}
     */
    private function documentAndHolder(Certification $certification, int $grantedDaysAgo): array
    {
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::CertificationHolders, $certification->public_id));
        [$person, $headers] = $this->signedIn();
        $this->travelTo($this->now->subDays($grantedDaysAgo));
        $this->grant($person, $certification);
        $this->travelTo($this->now);

        return [$document, $person, $headers];
    }

    /**
     * Whether a caller reads a document: answered it, or refused it for its audience.
     *
     * @param  Document  $document  The document.
     * @param  array<string, string>  $headers  The caller's headers.
     */
    private function reads(Document $document, array $headers): bool
    {
        $response = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $headers);
        if ($response->status() === 200) {
            return true;
        }
        $response->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');

        return false;
    }

    /**
     * One call of the list of the documents not in the menu, a page of a size.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $limit  The size of the page.
     * @return TestResponse<Response>
     */
    private function listCall(array $headers, int $limit): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/documents?inMenu=false&limit='.$limit, headers: $headers)->assertStatus(200)->assertJsonCount($limit, 'items');
    }

    /**
     * How many statements some work sends to the database.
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

    /**
     * A person in each case of {@see READS}, signed in: each granted the certification at the moment that
     * makes their holding stand so today, the revoked one granted today and revoked, and one holding another
     * certification today alone.
     *
     * @param  Certification  $certification  The document's certification.
     * @param  Certification  $another  Another certification.
     * @return array<string, array{0: Person, 1: array<string, string>}>
     */
    private function holders(Certification $certification, Certification $another): array
    {
        $grantedDaysAgo = [
            'current' => 0,
            'dueForRenewal' => self::VALIDITY_DAYS - self::RENEWAL_OPENS_DAYS + 2,
            'expired' => self::VALIDITY_DAYS + 3,
            'lastRenewableDay' => self::VALIDITY_DAYS - 1 + self::RENEWABLE_DAYS,
            'lapsed' => self::VALIDITY_DAYS + self::RENEWABLE_DAYS,
            'revoked' => 0,
        ];
        $callers = [];
        foreach (array_keys(self::READS) as $case) {
            $callers[$case] = $this->signedIn();
        }
        foreach ($grantedDaysAgo as $case => $days) {
            $this->travelTo($this->now->subDays($days));
            $this->grant($callers[$case][0], $certification);
        }
        $this->travelTo($this->now);
        $this->grant($callers['holdsAnother'][0], $another);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $callers['revoked'][0]->id)->sole();
        DB::transaction(fn (): CertificationHolding => $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Unsafe at the machine.'));

        return $callers;
    }

    /**
     * A certification with a validity period and a time to renew after it.
     */
    private function certification(): Certification
    {
        return DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(new CertificationFacts('Certification '.bin2hex(random_bytes(4)), '', null, self::VALIDITY_DAYS, self::RENEWAL_OPENS_DAYS, self::RENEWABLE_DAYS, [RenewalMethod::Grant], null, null, true)));
    }

    /**
     * Grant a person a certification by hand, now, as the certifications part grants it to another part.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function grant(Person $person, Certification $certification): void
    {
        $grants = $this->app->make(CertificationGrants::class);
        $this->assertTrue(DB::transaction(fn (): mixed => $grants->grant(null, $person, $grants->inUseForUpdate($certification->id) ?? $certification)));
    }

    /**
     * The audiences a search of documents keeps a caller to.
     *
     * @param  DocumentSearchSource  $search  The documents' search source.
     * @param  Caller  $caller  The caller.
     * @return list<string>
     */
    private function audiencesAsked(DocumentSearchSource $search, Caller $caller): array
    {
        $ask = $search->ask($caller, 'procedure', 10, 0);
        $this->assertNotNull($ask);
        foreach ($ask->conditions as $condition) {
            if ($condition->field === 'audience') {
                return array_map(strval(...), (array) $condition->value);
            }
        }

        return [];
    }

    /**
     * The ids of every document the list answers a caller, following its cursor.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<string>
     */
    private function listed(array $headers): array
    {
        $ids = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/documents?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $ids;
    }
}
