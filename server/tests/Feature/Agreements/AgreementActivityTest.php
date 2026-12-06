<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\People\PersonMerger;
use App\Enums\Activity\ActivityType;
use App\Enums\Agreements\AgreementActivity;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\People\Person;
use App\Services\Activity\ActivitySources;
use App\Support\Activity\ActivityLine;
use App\Support\Api\MergedBound;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Activity\ReadsUnderMirrors;

/**
 * The agreement lines of a person's activity (docs/design.md ADM-2, R525, AGR-3, AGR-8, MEM-14), through
 * the real permission function: each signature for the person, newest first, with the agreement, the
 * version, who signed, where, and whether it was voided; never the name as signed; a guardian's
 * signature reads as the guardian's; two pages neither repeat nor skip; a caller without the permission
 * to see agreements is given no line and the type is not offered; a merged record's signatures are
 * under the person kept; and the lines are read in the same statements, whatever the limit.
 */
final class AgreementActivityTest extends AgreementsTestCase
{
    use ReadsUnderMirrors;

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

    public function test_each_signature_comes_newest_first_with_its_facts_a_guardians_as_the_guardians_and_a_voided_one_marked(): void
    {
        [, $as] = $this->signedIn([Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersAgreementSignatureView]);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $agreement = $this->agreement();
        $byGuardian = $this->sign($agreement, $minor, $guardian);
        $this->travel(1)->minutes();
        $own = $this->sign($agreement, $minor);
        $this->travel(1)->minutes();
        $voided = $this->sign($agreement, $minor);
        DB::transaction(static fn (): bool => (new AgreementSignatureVoid(['agreement_signature_id' => $voided->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]))->save());

        $response = $this->callOperation('GET', $this->activityOf($minor).'?types=agreement', headers: $as);

        $response->assertStatus(200);
        $this->assertSame([$voided->public_id, $own->public_id, $byGuardian->public_id], $response->json('items.*.recordId'));
        $this->assertSame(['signed', 'signed', 'signed'], $response->json('items.*.what'));
        $facts = ['documentId' => $agreement->public_id, 'agreement' => $this->currentOf($agreement)->title, 'version' => '1', 'signer' => 'person', 'place' => 'portal'];
        $this->assertSame([...$facts, 'voided' => 'true'], ApiTestCase::withoutTags($response->json('items.0.facts')));
        $this->assertSame($facts, $response->json('items.1.facts'));
        $this->assertSame([...$facts, 'signer' => 'guardian'], ApiTestCase::withoutTags($response->json('items.2.facts')));
        $this->assertStringNotContainsString('Signed Name', (string) $response->getContent(), 'No line carries the name as signed.');
    }

    public function test_a_caller_without_the_permission_to_see_agreements_is_given_no_line_and_the_type_is_not_offered(): void
    {
        $as = $this->key([Permission::MembersActivityView, Permission::MembersPersonView]);
        $person = $this->people->person();
        $this->sign($this->agreement(), $person);

        $response = $this->callOperation('GET', $this->activityOf($person), headers: $as);

        $response->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('offeredTypes', []);
    }

    public function test_two_pages_neither_repeat_nor_skip_among_signatures_at_one_moment(): void
    {
        [, $as] = $this->signedIn([Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersAgreementSignatureView]);
        $person = $this->people->person();
        $older = $this->sign($this->agreement(), $person)->public_id;
        $this->travel(1)->minutes();
        $this->freezeTime();
        $atOnce = [];
        foreach (range(1, 3) as $each) {
            $atOnce[] = $this->sign($this->agreement(), $person)->public_id;
        }

        $first = $this->callOperation('GET', $this->activityOf($person).'?types=agreement&limit=2', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', $this->activityOf($person).'?types=agreement&limit=2&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);

        usort($atOnce, static fn (string $one, string $other): int => strcmp($other, $one));
        $this->assertSame([...$atOnce, $older], [...$first->json('items.*.recordId'), ...$second->json('items.*.recordId')]);
        $second->assertJsonPath('nextCursor', null);

        $this->assertReadsUnderMirrors($this->app->make(ActivitySources::class)->sourceOf(ActivityType::Agreement), $person);
    }

    public function test_a_merged_records_signatures_are_under_the_person_kept(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $signature = $this->sign($this->agreement(), $merged);
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, null));

        $lines = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Agreement)->lines($kept, MergedBound::newest(), 10);

        $this->assertSame([$signature->public_id], array_map(static fn (ActivityLine $line): string => $line->recordId->value, $lines));
        $this->assertSame(AgreementActivity::Signed, $lines[0]->what);
    }

    public function test_the_lines_are_read_in_the_same_statements_whatever_the_limit(): void
    {
        $person = $this->people->person();
        foreach (range(1, 6) as $each) {
            $this->sign($this->agreement(), $person);
            $this->travel(1)->minutes();
        }
        $source = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Agreement);
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });

        $statements = [];
        foreach ([2, 6] as $limit) {
            $before = $count;
            $this->assertCount($limit, $source->lines($person, MergedBound::newest(), $limit));
            $statements[] = $count - $before;
        }

        $this->assertSame($statements[0], $statements[1], 'Six lines cost what two do.');
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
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

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * The path of a person's activity.
     *
     * @param  Person  $person  The person.
     */
    private function activityOf(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/activity';
    }
}
