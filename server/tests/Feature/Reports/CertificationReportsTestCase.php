<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Requests\Certifications\GrantCertificationRequest;
use App\Http\Requests\Certifications\RevokeCertificationHoldingRequest;
use App\Http\Requests\Tools\SetToolRequirementsRequest;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Memberships\MembershipDays;
use App\Support\Refusal;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The base of the certification reports' tests (docs/design.md REP-4), on the reports part's base:
 * certifications of the test's own, granted by hand through the operation or brought in by the import,
 * and the reports run through the operation and read back by row. Every report reads everything on file,
 * so a test looks for the rows of the certifications it made, by their names.
 */
abstract class CertificationReportsTestCase extends ReportsTestCase
{
    /** The form requests of making areas and certifications, forgotten after each call. */
    private const array CERTIFICATION_REQUESTS = [CreateCertificationRequest::class, GrantCertificationRequest::class, RevokeCertificationHoldingRequest::class, CreateAreaRequest::class, SetToolRequirementsRequest::class];

    /** The figures of a certification that runs out: valid for 30 days, renewable 10 days before and after. */
    protected const array EXPIRING = ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 10, 'renewalMethods' => ['grant']];

    /**
     * Call an operation, as the base class does, forgetting the certifications' form requests after it.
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
        foreach (self::CERTIFICATION_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in who defines, grants and revokes certifications and makes areas, everywhere, and
     * sees the people they grant to. Signed in afresh after the clock moves.
     *
     * @param  ?Person  $person  Who; null for someone new.
     * @return array<string, string>
     */
    protected function keeper(?Person $person = null): array
    {
        [, $headers] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit, Permission::AccessToolCreate, Permission::AccessToolDelete, Permission::AccessToolEdit], person: $person);

        return $headers;
    }

    /**
     * A person signed in who runs reports and views every holding and every person's name.
     *
     * @return array<string, string>
     */
    protected function viewer(): array
    {
        [, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        return $headers;
    }

    /**
     * Define a certification through the operation.
     *
     * @param  array<string, string>  $as  The keeper's headers.
     * @param  array<string, mixed>  $fields  Its fields beside a name of its own.
     */
    protected function certification(array $as, array $fields = []): Certification
    {
        $id = (string) $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Certification '.$this->ids->next()->value, ...$fields], $as)->assertStatus(201)->json('id');

        return $this->stored(Certification::class)->where('public_id', $id)->firstOrFail();
    }

    /**
     * Make an area through the operation.
     *
     * @param  array<string, string>  $as  The keeper's headers.
     * @param  ?string  $parentId  The area it goes inside; null for a building.
     * @return string Its id.
     */
    protected function area(array $as, ?string $parentId = null): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value, 'parentId' => $parentId], $as)->assertStatus(201)->json('id');
    }

    /**
     * Mark certifications as required at an area through the operation.
     *
     * @param  array<string, string>  $as  The keeper's headers.
     * @param  string  $areaId  The area.
     * @param  list<Certification>  $certifications  The certifications.
     */
    protected function requiredAt(array $as, string $areaId, array $certifications): void
    {
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$areaId.'/requirements', ['certifications' => array_map(static fn (Certification $certification): array => ['certificationId' => $certification->public_id, 'required' => true], $certifications)], $as)->assertStatus(200);
    }

    /**
     * Make a tool in an area through the operation, listing some certifications.
     *
     * @param  array<string, string>  $as  The keeper's headers.
     * @param  string  $areaId  The area.
     * @param  list<Certification>  $certifications  What it lists.
     */
    protected function tool(array $as, string $areaId, array $certifications): Tool
    {
        $id = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value, 'areaId' => $areaId], $as)->assertStatus(201)->json('id');
        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$id.'/requirements', ['certificationIds' => array_map(static fn (Certification $certification): string => $certification->public_id, $certifications)], $as)->assertStatus(200);

        return $this->stored(Tool::class)->where('public_id', $id)->firstOrFail();
    }

    /**
     * How many members a run counts certified for each of some tools.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @param  list<Tool>  $tools  The tools looked for.
     * @return array<string, int> The certified members, by the tool's name, in the order of the names.
     */
    protected function certifiedOf(TestResponse $response, array $tools): array
    {
        $names = array_map(static fn (Tool $tool): string => $tool->name, $tools);
        $found = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            if (in_array($cells['tool'] ?? null, $names, true)) {
                $found[(string) $cells['tool']] = (int) $cells['certifiedMembers'];
            }
        }
        ksort($found, SORT_STRING);

        return $found;
    }

    /**
     * Grant a person a certification by hand through the operation.
     *
     * @param  array<string, string>  $as  The keeper's headers.
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     * @return string The holding's id.
     */
    protected function grant(array $as, Person $person, Certification $certification): string
    {
        return (string) $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id, 'note' => 'Checked one to one at the machine.'], $as)->assertStatus(200)->json('id');
    }

    /**
     * Bring a person's holding of a certification in as the import does, from today.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    protected function imported(Person $person, Certification $certification): void
    {
        $holdings = $this->app->make(CertificationHoldings::class);
        $today = $this->app->make(MembershipDays::class)->today();
        $this->assertTrue($this->actors->actingAs(FakeActorContext::person(), static fn (): bool|Refusal => $holdings->grantFromImport($person, $certification, $today)));
    }

    /**
     * Run a report through the operation, answered as declared and done at once.
     *
     * @param  string  $report  Its key.
     * @param  array<string, mixed>  $body  The run's body: its day or period.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    protected function runReport(string $report, array $body, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows of some certifications, each its cells by column with the row's person, in the run's order.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @param  list<Certification>  $certifications  The certifications looked for.
     * @return list<array<string, mixed>>
     */
    protected function rowsOf(TestResponse $response, array $certifications): array
    {
        $names = array_map(static fn (Certification $certification): string => $certification->name, $certifications);
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            if (in_array($cells['certification'] ?? null, $names, true)) {
                $rows[] = ['personId' => $row['personId'], ...$cells];
            }
        }

        return $rows;
    }

    /**
     * Today as the organization counts it, `Y-m-d`, some days on.
     *
     * @param  int  $offset  How many days on; negative for before.
     */
    protected function day(int $offset = 0): string
    {
        return $this->app->make(MembershipDays::class)->dayOf(now()->addDays($offset));
    }
}
