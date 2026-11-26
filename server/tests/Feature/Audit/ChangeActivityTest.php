<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\People\PersonMerger;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Models\People\Person;
use App\Services\Audit\ChangeActivitySource;
use App\Support\Api\Caller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Activity\ReadsUnderMirrors;

/**
 * The changes to a person's record in their activity (docs/design.md ADM-2, AUD-1, AUD-7, MEM-14), through
 * the whole API layer with the real source over the real audit trail: a line for the record's making and
 * for each change, naming its fields and who made it and never a value, a timestamp or an id; a write of
 * those alone a change that names no field; a reading of the record gives no
 * line; who made a change is named by id alone to a caller who may not see their name; a key's change
 * names the key; newest first, and two pages neither repeat nor skip; a merged
 * record's lines and the merge itself under the person kept; and a page read in the same statements
 * whatever its limit.
 */
final class ChangeActivityTest extends MembershipsTestCase
{
    use ReadsUnderMirrors;

    /** What an admin who reads the changes holds. */
    private const array AUDITOR = [Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::SystemAuditEntryView];

    public function test_the_making_and_a_change_name_their_fields_and_who_made_them_and_never_a_value(): void
    {
        [$admin, $as] = $this->signedIn(self::AUDITOR);
        $person = $this->people->person();
        $this->travel(1)->minutes();
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['displayName' => 'Sample Shown Name'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $response = $this->changes($person, $as)->assertStatus(200);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['change', 'change'], $response->json('items.*.type'));
        $this->assertSame(['changed', 'created'], $response->json('items.*.what'), 'Newest first.');
        $this->assertSame('displayName', $response->json('items.0.facts.fields'), 'The timestamp written with it is left out.');
        $this->assertSame([$admin->public_id, $admin->display_name], [$response->json('items.0.facts.byPersonId'), $response->json('items.0.facts.by')]);
        $this->assertNull($response->json('items.0.byKey'));
        $made = explode(',', (string) $response->json('items.1.facts.fields'));
        $this->assertContains('legalName', $made);
        $this->assertSame([], array_intersect(['id', 'publicId', 'createdAt', 'updatedAt', 'mergedIntoPersonId'], $made), 'No timestamp or id is named.');
        $this->assertSame($this->entryIds($person), $response->json('items.*.recordId'));
        $facts = (string) json_encode($response->json('items.*.facts'), JSON_THROW_ON_ERROR);
        foreach (['Sample Shown Name', $person->legal_name] as $value) {
            $this->assertStringNotContainsString($value, $facts, 'No value is in a fact.');
        }
    }

    public function test_a_write_of_left_out_fields_alone_is_a_change_that_names_no_field(): void
    {
        [, $as] = $this->signedIn(self::AUDITOR);
        $person = $this->people->person();
        $this->travel(1)->minutes();
        DB::transaction(static fn (): bool => $person->touch());

        $response = $this->changes($person, $as)->assertStatus(200);

        $response->assertJsonPath('items.0.what', 'changed')->assertJsonPath('items.0.facts.fields', '');
    }

    public function test_a_reading_of_the_record_gives_no_line(): void
    {
        [, $as] = $this->signedIn(self::AUDITOR);
        $person = $this->people->person();
        $lines = count((array) $this->changes($person, $as)->json('items'));
        $reads = DB::table('audit_entries')->where('record_public_id', $person->public_id)->where('type', 'sensitiveRead')->count();

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);

        $this->assertGreaterThan($reads, DB::table('audit_entries')->where('record_public_id', $person->public_id)->where('type', 'sensitiveRead')->count(), 'The reading is on the trail.');
        $this->assertCount($lines, (array) $this->changes($person, $as)->json('items'));
    }

    public function test_who_made_a_change_is_named_by_their_id_alone_to_a_caller_who_may_not_see_their_name(): void
    {
        [$admin, $as] = $this->signedIn(self::AUDITOR);
        $person = $this->people->person();
        $this->travel(1)->minutes();
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['displayName' => 'Sample Hidden By'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        // The source is made the first time the type is asked, with whose names the caller may see: here, nobody's.
        $this->app->instance(VisibleClassesOfMany::class, new class implements VisibleClassesOfMany
        {
            /**
             * No class of anyone's fields.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  list<Person>  $people  The people.
             * @return array<string, list<VisibilityClass>>
             */
            #[\Override]
            public function visibleClassesOfMany(Caller $caller, array $people): array
            {
                return [];
            }
        });

        $response = $this->changes($person, $as)->assertStatus(200);

        $response->assertJsonPath('items.0.facts.byPersonId', $admin->public_id);
        $this->assertArrayNotHasKey('by', (array) $response->json('items.0.facts'));
        $this->assertStringNotContainsString($admin->display_name, (string) $response->getContent());
    }

    public function test_a_keys_change_names_the_key(): void
    {
        [, $as] = $this->signedIn(self::AUDITOR);
        $key = $this->key([Permission::MembersPersonEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->person();
        $this->travel(1)->minutes();

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['displayName' => 'Sample Key Name'], $this->withTagOf('/api/v1/people/'.$person->public_id, $key['headers']))->assertStatus(200);

        $response = $this->changes($person, $as)->assertStatus(200);
        $response->assertJsonPath('items.0.what', 'changed')->assertJsonPath('items.0.byKey', $key['id']);
    }

    public function test_two_pages_neither_repeat_nor_skip_and_a_page_takes_the_same_statements_whatever_its_limit(): void
    {
        [$auditor, $as] = $this->signedIn(self::AUDITOR);
        $person = $this->people->person();
        $this->travelTo(CarbonImmutable::now()->addMinute()->startOfSecond());
        foreach (['One', 'Two', 'Three', 'Four'] as $index => $name) {
            if ($index === 2) {
                $this->travel(1)->minutes();
            }
            $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['displayName' => 'Sample Name '.$name], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        }
        $whole = $this->changes($person, $as)->assertStatus(200)->json('items.*.recordId');
        $this->assertSame($this->entryIds($person), $whole);
        $this->assertCount(5, $whole);

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->changes($person, $as, 'limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertStatus(200);
            $seen = [...$seen, ...$page->json('items.*.recordId')];
            $cursor = $page->json('nextCursor');
            $pages++;
        } while (is_string($cursor) && $pages < 10);
        $this->assertSame(3, $pages);
        $this->assertSame($whole, $seen);

        $this->assertSame(array_fill(0, 3, 1), array_map(fn (int $limit): int => $this->statementsOf($person, $as, $limit), [1, 3, 5]));

        $caller = $this->callers->caller($auditor);
        $this->assertReadsUnderMirrors($this->app->make(ChangeActivitySource::class, ['caller' => static fn (): Caller => $caller]), $person);
    }

    public function test_a_merged_records_lines_and_the_merge_are_read_under_the_person_kept(): void
    {
        [, $as] = $this->signedIn(self::AUDITOR);
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->travel(1)->minutes();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $response = $this->changes($kept, $as)->assertStatus(200);

        $this->assertSame($this->entryIds($kept, $merged), $response->json('items.*.recordId'));
        $this->assertContains('merged', (array) $response->json('items.*.what'));
        $this->assertSame(2, count(array_keys((array) $response->json('items.*.what'), 'created')), 'The making of each record.');
    }

    /**
     * Call an operation, as the base class does, forgetting the list's form request after it.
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

    /**
     * A page of the changes in a person's activity.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  More of the query, without its ampersand.
     * @return TestResponse<Response>
     */
    private function changes(Person $person, array $as, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=change'.($query === '' ? '' : '&'.$query), headers: $as);
    }

    /**
     * The ids of the writes to some people's records, newest first and at one moment by id, the greater
     * first, byte by byte.
     *
     * @param  Person  ...$people  The people.
     * @return list<string>
     */
    private function entryIds(Person ...$people): array
    {
        $rows = DB::table('audit_entries')->where('record_type', 'person')->whereIn('record_public_id', array_map(static fn (Person $one): string => $one->public_id, $people))
            ->where('type', 'change')->whereIn('action', ['created', 'updated'])->orderByDesc('created_at')->orderByRaw('public_id COLLATE "C" DESC')->pluck('public_id')->all();

        return array_values(array_map('strval', $rows));
    }

    /**
     * How many statements a first page of a person's changes takes over the audit trail.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  int  $limit  The page's limit.
     */
    private function statementsOf(Person $person, array $as, int $limit): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->changes($person, $as, 'limit='.$limit)->assertStatus(200)->assertJsonCount($limit, 'items');
        DB::disableQueryLog();
        $count = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => preg_match('/^select .*\\bfrom "audit_entries"/i', ltrim((string) $query['query'])) === 1));
        DB::flushQueryLog();

        return $count;
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array{id: string, headers: array<string, string>} Its id, and the header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['id' => (string) $made->json('integrationKey.id'), 'headers' => ['MH-Integration-Key' => (string) $made->json('key')]];
    }
}
