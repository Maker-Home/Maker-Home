<?php

declare(strict_types=1);

namespace Tests\Feature\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Models\People\Person;
use App\Services\Activity\ActivityReader;
use App\Services\Activity\ActivitySources;
use App\Support\Activity\ActivityLine;
use Database\Fixtures\AccessCardFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Activity\FakeActivitySource;
use Tests\Support\Activity\SampleActivityWhat;
use Tests\Support\MemoryLogger;

/**
 * Listing a person's activity (docs/design.md ADM-2, R525, P6, SEC-10, SEC-59), through the whole API
 * layer with sources of the test's own: the lines of every source merged newest first, and at one moment
 * in the order of the types; two pages that neither repeat nor skip a line; a type the caller may not see
 * gives no line and is not offered; a type that asks a reauthentication is held back without one and named, and
 * shown with one; a source that throws is left out and logged, and the others answer; nothing is
 * stored, and no table holds the list. Beside those, the standards' cases: a person the caller may not
 * see is answered as an id that names nobody, an undeclared field and a cursor this list did not give are
 * refused, and the answer is marked not to be stored.
 */
final class ListPersonActivityTest extends MembershipsTestCase
{
    /** What an admin who reads the list holds, and the permissions of the message, payment and scan sources. */
    private const array READER = [Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MessagesMessageView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView];

    private FakeActivitySource $scans;

    private FakeActivitySource $messages;

    private FakeActivitySource $payments;

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->scans = new FakeActivitySource(ActivityType::Scan, [Permission::AccessAccessRecordView], asksReauthentication: true);
        $this->messages = new FakeActivitySource(ActivityType::Message, [Permission::MessagesMessageView, Permission::MessagesMessageMineView]);
        $this->payments = new FakeActivitySource(ActivityType::Payment, [Permission::MoneyPaymentView, Permission::MoneyPaymentMineView]);
        // A registry of the test's own sources alone, in place of the one the parts filled.
        $sources = new ActivitySources;
        $this->app->instance(ActivitySources::class, $sources);
        // Added out of the types' order, so the order of the answer is the types' and not the parts'.
        $sources->add(ActivityType::Payment, fn (): ActivitySource => $this->payments);
        $sources->add(ActivityType::Message, fn (): ActivitySource => $this->messages);
        $sources->add(ActivityType::Scan, fn (): ActivitySource => $this->scans);
        $this->log = new MemoryLogger;
        $this->app->when(ActivityReader::class)->needs(LoggerInterface::class)->give(fn (): LoggerInterface => $this->log);
    }

    /**
     * Call an operation, as the base class does, forgetting the form request of the list after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListPersonActivityRequest::class);

        return $response;
    }

    public function test_the_lines_of_every_source_come_newest_first_and_at_one_moment_in_the_order_of_the_types(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $moment = now()->subHour()->toDateTimeImmutable();
        $payment = $this->line($moment);
        $message = $this->line($moment, SampleActivityWhat::AlsoHappened, ['channel' => 'email']);
        $scan = $this->line($moment);
        $newest = $this->line($moment->modify('+1 second'));
        $oldest = $this->line($moment->modify('-1 second'));
        $this->payments->hold($person, [$payment, $oldest]);
        $this->messages->hold($person, [$message, $newest]);
        $this->scans->hold($person, [$scan]);

        $response = $this->callOperation('GET', $this->activityOf($person), headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'), 'The answer is marked not to be stored.');
        $this->assertSame([$newest->recordId->value, $scan->recordId->value, $message->recordId->value, $payment->recordId->value, $oldest->recordId->value], $response->json('items.*.recordId'));
        $this->assertSame(['message', 'scan', 'message', 'payment', 'payment'], $response->json('items.*.type'));
        $this->assertSame(['etag', 'type', 'what', 'at', 'recordId', 'facts', 'place', 'byKey'], array_keys((array) $response->json('items.0')));
        $response->assertJsonPath('items.2.what', 'alsoHappened')->assertJsonPath('items.2.facts', ['channel' => 'email'])->assertJsonPath('items.2.place', null)->assertJsonPath('items.2.byKey', null);
        $response->assertJsonPath('nextCursor', null)->assertJsonPath('offeredTypes', ['scan', 'message', 'payment'])->assertJsonPath('waitingOnReauthentication', []);
        $again = $this->callOperation('GET', $this->activityOf($person), headers: $as);
        $this->assertSame($response->json('items'), $again->json('items'), 'The order is fixed: the same call gives the same order.');
    }

    public function test_a_personal_token_its_person_narrowed_reads_only_the_sources_of_its_areas_and_one_of_everything_reads_them_all(): void
    {
        [$admin, $browser] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $moment = now()->subHour()->toDateTimeImmutable();
        $this->payments->hold($person, [$this->line($moment)]);
        $this->messages->hold($person, [$this->line($moment->modify('+1 second'))]);
        $this->scans->hold($person, [$this->line($moment->modify('+2 seconds'))]);
        $narrowed = $this->callers->withPersonalToken($admin, [TokenScope::MembersRead, TokenScope::MessagesRead, TokenScope::RolePowers])['headers'];
        $whole = $this->callers->withPersonalToken($admin)['headers'];

        $this->callOperation('GET', $this->activityOf($person), headers: $narrowed)->assertStatus(200)
            ->assertJsonPath('offeredTypes', ['message'])->assertJsonPath('items.*.type', ['message']);
        $asPerson = $this->callOperation('GET', $this->activityOf($person), headers: $browser)->assertStatus(200);
        $asWhole = $this->callOperation('GET', $this->activityOf($person), headers: $whole)->assertStatus(200);
        $this->assertSame(['scan', 'message', 'payment'], $asWhole->json('offeredTypes'));
        $this->assertSame($asPerson->json('items'), $asWhole->json('items'), 'A token of everything reads the whole feed as its person does.');
    }

    public function test_two_pages_neither_repeat_nor_skip_a_line_among_lines_at_one_moment(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $moment = now()->subDay()->toDateTimeImmutable();
        $lines = [];
        foreach ([$this->payments, $this->messages, $this->scans] as $source) {
            $held = [$this->line($moment), $this->line($moment), $this->line($moment->modify('-1 minute'))];
            $source->hold($person, $held);
            $lines = [...$lines, ...$held];
        }

        $seen = [];
        $pages = 0;
        $cursor = null;
        do {
            $response = $this->callOperation('GET', $this->activityOf($person).'?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as);
            $response->assertStatus(200);
            $this->assertLessThanOrEqual(2, count((array) $response->json('items')));
            $seen = [...$seen, ...$response->json('items.*.recordId')];
            $cursor = $response->json('nextCursor');
            $pages++;
        } while (is_string($cursor) && $pages < 10);

        $this->assertSame(5, $pages, 'Nine lines, two to a page.');
        $this->assertSame(count($seen), count(array_unique($seen)), 'No line is given twice.');
        $this->assertEqualsCanonicalizing(array_map(static fn (ActivityLine $line): string => $line->recordId->value, $lines), $seen, 'No line is skipped.');
        $this->assertSame([3], array_values(array_unique(array_map(static fn (array $asked): int => $asked['limit'], $this->payments->asked))), 'Each source is asked for one line more than the page holds.');
        $this->assertCount(5, $this->payments->asked, 'Once a page.');
        $whole = $this->callOperation('GET', $this->activityOf($person), headers: $as);
        $this->assertSame($whole->json('items.*.recordId'), $seen, 'The pages together are the list in one page.');
    }

    public function test_a_cursor_goes_on_from_its_line_when_the_types_asked_change_between_pages(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $moment = now()->subHour()->toDateTimeImmutable();
        $scan = $this->line($moment);
        $payments = [$this->line($moment), $this->line($moment->modify('-1 second'))];
        $this->scans->hold($person, [$scan]);
        $this->payments->hold($person, $payments);

        $first = $this->callOperation('GET', $this->activityOf($person).'?limit=1', headers: $as)->assertStatus(200);
        $rest = $this->callOperation('GET', $this->activityOf($person).'?types=payment&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);

        $this->assertSame([$scan->recordId->value], $first->json('items.*.recordId'));
        $this->assertSame(array_map(static fn (ActivityLine $line): string => $line->recordId->value, $payments), $rest->json('items.*.recordId'), 'A cursor at a line of a type no longer asked goes on from that line.');
    }

    public function test_a_type_the_caller_may_not_see_gives_no_line_and_is_not_offered(): void
    {
        [, $as] = $this->signedIn([Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MessagesMessageView]);
        $person = $this->people->person();
        $message = $this->line(now()->subHour()->toDateTimeImmutable());
        $this->messages->hold($person, [$message]);
        $this->payments->hold($person, [$this->line(now()->subMinutes(5)->toDateTimeImmutable())]);
        $this->scans->hold($person, [$this->line(now()->subMinutes(5)->toDateTimeImmutable())]);

        $response = $this->callOperation('GET', $this->activityOf($person), headers: $as);
        $narrowed = $this->callOperation('GET', $this->activityOf($person).'?types=payment', headers: $as);

        $response->assertStatus(200)->assertJsonPath('offeredTypes', ['message'])->assertJsonPath('waitingOnReauthentication', []);
        $this->assertSame([$message->recordId->value], $response->json('items.*.recordId'));
        $narrowed->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('offeredTypes', ['message'])->assertJsonPath('waitingOnReauthentication', []);
        $this->assertSame([], $this->payments->asked, 'A source whose permission the caller lacks is never asked.');
        $this->assertSame([], $this->scans->asked);
        $this->assertSame([], $this->reauthentications->asked, 'No reauthentication is asked of a caller who may not see the type that asks one.');
    }

    public function test_a_type_that_asks_a_reauthentication_is_held_back_without_one_and_named_and_shown_with_one(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $scan = $this->line(now()->subMinutes(5)->toDateTimeImmutable(), facts: ['reason' => 'membershipLapsed']);
        $message = $this->line(now()->subHour()->toDateTimeImmutable());
        $this->scans->hold($person, [$scan]);
        $this->messages->hold($person, [$message]);
        $this->reauthentications->given = false;

        $without = $this->callOperation('GET', $this->activityOf($person), headers: $as);

        $without->assertStatus(200)->assertJsonPath('waitingOnReauthentication', ['scan'])->assertJsonPath('offeredTypes', ['scan', 'message', 'payment']);
        $this->assertSame([$message->recordId->value], $without->json('items.*.recordId'));
        $this->assertStringNotContainsString($scan->recordId->value, (string) $without->getContent());
        $this->assertSame([], $this->scans->asked, 'The source is not asked without the reauthentication.');
        $this->assertSame([[Reauthentication::Recent, 'listPersonActivity', [$person->public_id]]], $this->reauthentications->asked, 'A recent reauthentication is asked, once.');
        $this->callOperation('GET', $this->activityOf($person).'?types=message', headers: $as)->assertStatus(200)->assertJsonPath('waitingOnReauthentication', []);
        $this->assertCount(1, $this->reauthentications->asked, 'No reauthentication is asked where no type that asks one is asked for.');

        $this->reauthentications->given = true;
        $with = $this->callOperation('GET', $this->activityOf($person), headers: $as);

        $with->assertStatus(200)->assertJsonPath('waitingOnReauthentication', [])->assertJsonPath('items.0.recordId', $scan->recordId->value)->assertJsonPath('items.0.facts.reason', 'membershipLapsed');
    }

    public function test_the_total_sums_the_sources_asked_and_counts_none_held_back_for_a_reauthentication(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $this->scans->hold($person, [$this->line(now()->subMinutes(5)->toDateTimeImmutable())]);
        $this->messages->hold($person, [$this->line(now()->subHour()->toDateTimeImmutable()), $this->line(now()->subHours(2)->toDateTimeImmutable())]);
        $this->payments->hold($person, [$this->line(now()->subHours(3)->toDateTimeImmutable())]);

        $this->reauthentications->given = false;
        $without = $this->callOperation('GET', $this->activityOf($person).'?limit=1&returnTotalSize=true', headers: $as)->assertStatus(200);
        $this->reauthentications->given = true;
        $with = $this->callOperation('GET', $this->activityOf($person).'?limit=1&returnTotalSize=true', headers: $as)->assertStatus(200);
        $notAsked = $this->callOperation('GET', $this->activityOf($person).'?limit=1', headers: $as)->assertStatus(200);

        $this->assertSame([3, false], [$without->json('totalSize'), $without->json('totalSizeIsMore')], 'The scans held back count nothing.');
        $this->assertSame([4, false], [$with->json('totalSize'), $with->json('totalSizeIsMore')], 'Every source asked is summed.');
        $this->assertArrayNotHasKey('totalSize', (array) $notAsked->json());
        $this->assertArrayNotHasKey('totalSizeIsMore', (array) $notAsked->json());
    }

    public function test_a_source_that_throws_is_left_out_and_logged_and_the_others_answer(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $message = $this->line(now()->subHour()->toDateTimeImmutable());
        $this->messages->hold($person, [$message]);
        $this->payments->hold($person, [$this->line(now()->subMinutes(5)->toDateTimeImmutable())]);
        $this->payments->whenAsked = static function (): void {
            // A read that fails in the database, which would spoil the call's transaction were it not under a savepoint.
            DB::select('select * from a_table_nobody_made_sample_secret');
        };

        $response = $this->callOperation('GET', $this->activityOf($person), headers: $as);

        $response->assertStatus(200)->assertJsonPath('offeredTypes', ['scan', 'message', 'payment']);
        $this->assertSame([$message->recordId->value], $response->json('items.*.recordId'));
        $this->assertCount(1, $this->payments->asked, 'It was asked, and failed.');
        $errors = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame('An activity source failed and its lines are left out', $errors[0]['message']);
        $this->assertSame('payment', $errors[0]['context']['type'] ?? null);
        $this->assertStringNotContainsString('sample_secret', (string) json_encode($errors[0]), 'The fault\'s message, which carries its statement, is not logged.');
    }

    public function test_a_source_is_asked_under_a_savepoint_and_nothing_it_writes_is_kept(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $this->messages->hold($person, [$this->line(now()->subHour()->toDateTimeImmutable())]);
        $entries = $this->auditEntries();
        $this->messages->whenAsked = function (): void {
            $this->people->person(name: 'Sample Written Person');
        };

        $this->callOperation('GET', $this->activityOf($person), headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');

        $this->assertSame(0, $this->stored(Person::class)->where('display_name', 'Sample Written Person')->count(), 'What a source wrote is rolled back.');
        $this->assertSame($entries, $this->auditEntries(), 'Reading the list stores nothing.');
    }

    public function test_no_table_holds_the_list(): void
    {
        $tables = array_map(static fn (mixed $name): string => is_string($name) ? $name : '', DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->pluck('table_name')->all());

        $this->assertContains('people', $tables, 'The place read is the run\'s own schema.');
        // The one such table is where an integration key's own last calls are kept, which is not this list.
        $this->assertSame(['key_activity'], array_values(array_filter($tables, static fn (string $table): bool => str_contains($table, 'activit'))));
    }

    public function test_a_person_the_caller_may_not_see_is_answered_exactly_as_an_id_nobody_has(): void
    {
        // A role at a level of members gives every person's name, so the caller is a key given the list alone.
        $as = $this->key([Permission::MembersActivityView, Permission::MessagesMessageView]);
        $hidden = $this->people->person(name: 'Sample Hidden Person');
        $this->messages->hold($hidden, [$this->line(now()->subHour()->toDateTimeImmutable())]);

        $toHidden = $this->callOperation('GET', $this->activityOf($hidden), headers: $as);
        $toNobody = $this->callOperation('GET', $this->activityOf($this->unknownId()->value), headers: $as);

        $toNobody->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame([$toNobody->getStatusCode(), $toNobody->getContent()], [$toHidden->getStatusCode(), $toHidden->getContent()]);
        $this->assertSame([], $this->messages->asked);
    }

    public function test_a_member_reading_their_own_activity_is_refused_since_no_relationship_gives_it(): void
    {
        [$member, $as] = $this->signedIn();
        $this->messages->hold($member, [$this->line(now()->subHour()->toDateTimeImmutable())]);

        $this->callOperation('GET', $this->activityOf($member), headers: $as)->assertStatus(403)->assertJsonPath('error.permission', 'members.activity.view');
        $this->assertSame([], $this->messages->asked);
    }

    public function test_an_undeclared_field_a_type_not_in_the_list_a_limit_over_fifty_and_a_cursor_this_list_did_not_give_are_refused(): void
    {
        [, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();

        $this->callOperation('GET', $this->activityOf($person).'?since=yesterday', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['since']]]);
        foreach (['types=door', 'types=scan,', 'types=scan%20message', 'limit=51', 'limit=0'] as $query) {
            $this->callOperation('GET', $this->activityOf($person).'?'.$query, headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }
        $this->callOperation('GET', $this->activityOf($person).'?cursor=notOneThisListGave', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $this->activityOf($person).'?limit=50&types=scan,message', headers: $as)->assertStatus(200);
    }

    public function test_a_cursor_another_list_sealed_is_refused(): void
    {
        [, $as] = $this->signedIn([...self::READER, Permission::AccessAccessCardView]);
        $person = $this->people->person();
        $cards = $this->app->make(AccessCardFixture::class);
        $cards->assign($person);
        $cards->assign($person);
        $other = (string) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/accessCards?limit=1', headers: $as)->assertStatus(200)->json('nextCursor');
        $this->assertNotSame('', $other);

        $this->callOperation('GET', $this->activityOf($person).'?cursor='.urlencode($other), headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    public function test_a_key_given_the_list_and_a_types_permission_reads_it_standing_for_the_reauthentication_a_type_asks(): void
    {
        $as = $this->key([Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MessagesMessageView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView]);
        $person = $this->people->person();
        $message = $this->line(now()->subHour()->toDateTimeImmutable());
        $this->messages->hold($person, [$message]);
        $this->scans->hold($person, [$this->line(now()->subMinutes(5)->toDateTimeImmutable())]);
        $this->reauthentications->given = false;

        $response = $this->callOperation('GET', $this->activityOf($person), headers: $as);

        $response->assertStatus(200)->assertJsonPath('offeredTypes', ['scan', 'message'])->assertJsonPath('waitingOnReauthentication', []);
        $this->assertCount(2, (array) $response->json('items'));
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...self::READER]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * The path of a person's activity.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    private function activityOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/activity';
    }

    /**
     * A line of a record of the test's own.
     *
     * @param  \DateTimeImmutable  $at  Its moment.
     * @param  SampleActivityWhat  $what  What happened.
     * @param  array<string, string>  $facts  Its facts.
     */
    private function line(\DateTimeImmutable $at, SampleActivityWhat $what = SampleActivityWhat::Happened, array $facts = []): ActivityLine
    {
        return new ActivityLine($what, $at, $this->ids->next(), $facts);
    }
}
