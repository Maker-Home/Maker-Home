<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\People\PersonInclude;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Services\AccessCards\AccessCardsInclude;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\Certifications\PersonCertificationHoldingsInclude;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Services\Includes\RecordIncludes;
use App\Services\Recovery\RecoveryCaseMessagesInclude;
use App\Services\Recovery\RecoveryCaseNotesInclude;
use App\Services\Registrations\PersonSignatureRequestsInclude;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use Tests\Support\Includes\SampleIncludedObject;
use Tests\Support\Includes\SampleRecordInclude;
use Tests\TestCase;

/**
 * The contract writes a read's includes from the includes its parts added (docs/design.md API-25, R577,
 * R578): `x-includable` on the read, the record's schema of its includes, and the three fields of the
 * record, none required; and it stops where an include and its read do not agree.
 */
final class IncludesContractTest extends TestCase
{
    public function test_the_read_of_a_person_carries_each_include_and_the_person_the_three_fields_none_required(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $read = $contract['paths']['/api/v1/people/{personId}']['get'] ?? null;
        $this->assertIsArray($read);
        $includable = $read['x-includable'] ?? null;
        $this->assertIsArray($includable);
        $schemas = $contract['components']['schemas'] ?? [];
        $this->assertIsArray($schemas);

        $this->assertSame(['messages', 'agreements', 'identityChecks', 'accessCards', 'certificationHoldings', 'signatureRequests'], array_keys($includable), 'In the order of the enum.');
        $this->assertSame(['type' => 'list', 'permission' => 'messages.message.view', 'messages.message.mine.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 3, 'size' => 10, 'continuedBy' => 'listPersonMessages'], $includable['messages']);
        $this->assertSame([
            'messages' => ['$ref' => '#/components/schemas/messageRecordList'],
            'agreements' => ['$ref' => '#/components/schemas/personAgreementList'],
            'identityChecks' => ['$ref' => '#/components/schemas/identityCheckList'],
            'accessCards' => ['$ref' => '#/components/schemas/accessCardList'],
            'certificationHoldings' => ['$ref' => '#/components/schemas/certificationHoldingList'],
            'signatureRequests' => ['$ref' => '#/components/schemas/signatureRequestList'],
        ], $schemas['personIncluded']['properties'] ?? null, 'Each is its list\'s own answer.');
        $this->assertArrayNotHasKey('required', $schemas['personIncluded']);
        $person = $schemas['person'];
        $this->assertIsArray($person);
        $this->assertSame(['$ref' => '#/components/schemas/personIncluded'], array_intersect_key($person['properties']['included'], ['$ref' => true]));
        $this->assertSame(['$ref' => '#/components/schemas/personInclude'], $person['properties']['includeWaiting']['items'] ?? null);
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertNotContains($field, $person['required'] ?? [], $field);
            $this->assertStringContainsString('Given only by a read that sent `include`', (string) ($person['properties'][$field]['description'] ?? ''), $field);
        }
        $this->assertSame(['$ref' => '#/components/schemas/personSummary'], $schemas['personSummaryList']['properties']['items']['items'] ?? null);
    }

    public function test_an_object_include_is_its_resource_whole_and_has_no_size_and_no_list(): void
    {
        $includes = new RecordIncludes;
        $includes->add(PersonInclude::Messages, static fn (): RecordInclude => new SampleRecordInclude(PersonInclude::Messages, Permission::MessagesMessageView, Permission::MessagesMessageMineView, static fn (): object => new SampleIncludedObject('A note.'), continuedBy: null, size: null, resource: SampleIncludedObject::class));
        $includes->add(PersonInclude::Agreements, fn (): RecordInclude => $this->app->make(PersonAgreementsInclude::class));
        $includes->add(PersonInclude::IdentityChecks, fn (): RecordInclude => $this->app->make(PersonIdentityChecksInclude::class));
        $includes->add(PersonInclude::AccessCards, fn (): RecordInclude => $this->app->make(AccessCardsInclude::class));
        $includes->add(PersonInclude::CertificationHoldings, fn (): RecordInclude => $this->app->make(PersonCertificationHoldingsInclude::class));
        $includes->add(PersonInclude::SignatureRequests, fn (): RecordInclude => $this->app->make(PersonSignatureRequestsInclude::class));
        $this->addCaseIncludes($includes);
        $this->app->instance(RecordIncludes::class, $includes);

        $contract = $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);
        $read = $contract['paths']['/api/v1/people/{personId}']['get'] ?? null;
        $this->assertIsArray($read);
        $schemas = $contract['components']['schemas'] ?? null;
        $this->assertIsArray($schemas);

        $this->assertSame(['type' => 'object', 'permission' => 'messages.message.view', 'messages.message.mine.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 1], $read['x-includable']['messages'] ?? null);
        $this->assertSame(['$ref' => '#/components/schemas/sampleIncludedObject'], $schemas['personIncluded']['properties']['messages'] ?? null);
        $this->assertSame(['note'], $schemas['sampleIncludedObject']['required'] ?? null);
    }

    public function test_the_contract_stops_at_a_case_no_part_added_a_list_continued_by_no_operation_and_a_read_and_its_include_field_that_disagree(): void
    {
        $includes = new RecordIncludes;
        $includes->add(PersonInclude::Messages, static fn (): RecordInclude => new SampleRecordInclude(PersonInclude::Messages, Permission::MessagesMessageView, Permission::MessagesMessageMineView, static fn (): object => new \stdClass, continuedBy: 'listNothingAtAll'));

        $this->assertSame([
            'readPerson: the include agreements of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include identityChecks of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include accessCards of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include certificationHoldings of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include signatureRequests of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include messages is continued by listNothingAtAll, which is not among the operations written',
        ], array_values(array_filter($this->problems($includes), static fn (string $problem): bool => str_starts_with($problem, 'readPerson: '))));
        $this->assertNotSame([], array_filter($this->problems($includes), static fn (string $problem): bool => str_ends_with($problem, ': the include messages of readPerson is continued by listNothingAtAll, which is no operation that answers a body')), 'The person\'s schema of its includes cannot be written either.');
        $this->assertSame(['readPerson: it takes include, and no include is added for it', 'readRecoveryCase: it takes include, and no include is added for it'], $this->problems(new RecordIncludes));
    }

    /**
     * Add the includes of a case's read as the recovery part adds them, so the contract stops at no read
     * but the one a test is about.
     *
     * @param  RecordIncludes  $includes  The includes.
     */
    private function addCaseIncludes(RecordIncludes $includes): void
    {
        $includes->add(RecoveryCaseInclude::Messages, fn (): RecordInclude => $this->app->make(RecoveryCaseMessagesInclude::class));
        $includes->add(RecoveryCaseInclude::Notes, fn (): RecordInclude => $this->app->make(RecoveryCaseNotesInclude::class));
    }

    /**
     * What stops the contract of the application's routes with these includes; none where it is written.
     *
     * @param  RecordIncludes  $includes  The includes.
     * @return list<string>
     */
    private function problems(RecordIncludes $includes): array
    {
        $this->app->instance(RecordIncludes::class, $includes);
        try {
            $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);
        } catch (ContractError $error) {
            return $error->problems;
        }

        return [];
    }
}
