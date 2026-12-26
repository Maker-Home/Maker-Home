<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationInclude;
use App\Enums\Documents\DocumentInclude;
use App\Enums\Items\ItemInclude;
use App\Enums\People\PersonInclude;
use App\Enums\Programs\ProgramInclude;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Enums\Registrations\RegistrationInclude;
use App\Enums\Sessions\SessionInclude;
use App\Enums\SignIn\CurrentTokenInclude;
use App\Services\AccessCards\AccessCardsInclude;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\AppData\AppDataInclude;
use App\Services\Badges\BadgeEnrollmentsInclude;
use App\Services\Certifications\CertificationHoldingsInclude;
use App\Services\Certifications\PersonCertificationHoldingsInclude;
use App\Services\Certifications\PersonRequirementsInclude;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\DirectorySyncs\ProgramDirectorySyncsInclude;
use App\Services\Documents\DocumentVersionsInclude;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Services\Includes\RecordIncludes;
use App\Services\Items\ItemUnitsInclude;
use App\Services\Items\ItemWaitlistEntriesInclude;
use App\Services\Items\PersonRecurringItemsInclude;
use App\Services\Ledger\AccountInvoicesInclude;
use App\Services\Ledger\AccountPaymentsInclude;
use App\Services\NoShows\PersonNoShowsInclude;
use App\Services\NoShows\PersonRegistrationBlocksInclude;
use App\Services\Payments\AccountPaymentMethodsInclude;
use App\Services\People\PersonAffiliationsInclude;
use App\Services\People\PersonNoteInclude;
use App\Services\Recovery\RecoveryCaseMessagesInclude;
use App\Services\Recovery\RecoveryCaseNotesInclude;
use App\Services\Registrations\PersonRegistrationsInclude;
use App\Services\Registrations\PersonSignatureRequestsInclude;
use App\Services\Registrations\RegistrationMessagesInclude;
use App\Services\Registrations\RegistrationsInclude;
use App\Services\Registrations\SessionAccessRecordsInclude;
use App\Services\Registrations\SessionCheckInTabletsInclude;
use App\Services\Registrations\SessionPurchasesInclude;
use App\Services\Registrations\SessionSignatureRequestsInclude;
use App\Services\Registrations\SessionWaitlistEntriesInclude;
use App\Services\Registrations\WalkInCodesInclude;
use App\Services\Sessions\ProgramSessionsInclude;
use App\Services\SignIn\PersonalTokensInclude;
use App\Services\SignIn\SignInSessionsInclude;
use App\Services\TimeEntries\SessionTimeEntriesInclude;
use App\Services\Violations\PersonViolationsInclude;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use Tests\Support\Includes\SampleIncludedObject;
use Tests\Support\Includes\SampleRecordInclude;
use Tests\TestCase;

/** The contract writes a read's includes from the includes its parts added (API-25). */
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

        $this->assertSame(['messages', 'agreements', 'identityChecks', 'affiliations', 'accessCards', 'certificationHoldings', 'signatureRequests', 'recurringItems', 'signInSessions', 'personalTokens', 'badgeEnrollments', 'registrations', 'noShows', 'note', 'violations', 'requirements', 'registrationBlocks'], array_keys($includable), 'In the order of the enum.');
        $this->assertSame(['type' => 'list', 'permission' => 'messages.message.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 11, 'size' => 10, 'listOperationId' => 'listPersonMessages'], $includable['messages']);
        $this->assertSame([
            'messages' => ['$ref' => '#/components/schemas/messageRecordList'],
            'agreements' => ['$ref' => '#/components/schemas/personAgreementList'],
            'identityChecks' => ['$ref' => '#/components/schemas/identityCheckList'],
            'affiliations' => ['$ref' => '#/components/schemas/affiliationList'],
            'accessCards' => ['$ref' => '#/components/schemas/accessCardList'],
            'certificationHoldings' => ['$ref' => '#/components/schemas/certificationHoldingList'],
            'signatureRequests' => ['$ref' => '#/components/schemas/signatureRequestList'],
            'recurringItems' => ['$ref' => '#/components/schemas/recurringItemList'],
            'signInSessions' => ['$ref' => '#/components/schemas/signInSessionList'],
            'personalTokens' => ['$ref' => '#/components/schemas/personalTokenList'],
            'badgeEnrollments' => ['$ref' => '#/components/schemas/badgeEnrollmentList'],
            'registrations' => ['$ref' => '#/components/schemas/registrationList'],
            'noShows' => ['$ref' => '#/components/schemas/personNoShowList'],
            'note' => ['$ref' => '#/components/schemas/personNote'],
            'violations' => ['$ref' => '#/components/schemas/violationList'],
            'requirements' => ['$ref' => '#/components/schemas/personRequirements'],
            'registrationBlocks' => ['$ref' => '#/components/schemas/registrationBlockList'],
        ], self::references((array) ($schemas['personIncluded']['properties'] ?? null)), 'Each is its list\'s own answer, or the note\'s own.');
        $this->assertNotContains('', array_map(static fn (array $include): string => (string) ($include['description'] ?? ''), (array) $schemas['personIncluded']['properties']), 'Each says what it is, in the words of its case.');
        $this->assertSame(['type' => 'object', 'permission' => 'members.personNote.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 1], $includable['note'], 'The note is one object.');
        $this->assertSame('object', $includable['requirements']['type'] ?? null, 'What entering requires is one object, the record its read answers.');
        $this->assertArrayNotHasKey('required', $schemas['personIncluded']);
        $person = $schemas['person'];
        $this->assertIsArray($person);
        $this->assertSame(['$ref' => '#/components/schemas/personIncluded'], array_intersect_key($person['properties']['included'], ['$ref' => true]));
        $this->assertSame(['$ref' => '#/components/schemas/personInclude'], $person['properties']['includeWaiting']['items'] ?? null);
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertNotContains($field, $person['required'] ?? [], $field);
            $this->assertStringContainsString('Given only by a read that sent `include`', (string) ($person['properties'][$field]['description'] ?? ''), $field);
        }
        $this->assertSame(['$ref' => '#/components/schemas/reference'], $schemas['referenceList']['properties']['items']['items'] ?? null);
    }

    public function test_the_read_of_an_account_carries_its_three_includes_each_continued_by_a_list_under_the_payer(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $read = $contract['paths']['/api/v1/people/{personId}/account']['get'] ?? null;
        $this->assertIsArray($read);
        $schemas = $contract['components']['schemas'] ?? [];
        $this->assertIsArray($schemas);

        $this->assertSame(['paymentMethods', 'invoices', 'payments'], array_keys((array) ($read['x-includable'] ?? null)));
        $this->assertSame(['listPersonPaymentMethods', 'listPersonInvoices', 'listPersonPayments'], array_column((array) $read['x-includable'], 'listOperationId'));
        $this->assertSame([10, 50, 50], array_column((array) $read['x-includable'], 'size'));
        $this->assertContains('include', array_column((array) ($read['parameters'] ?? []), 'name'));
        $this->assertSame([
            'paymentMethods' => ['$ref' => '#/components/schemas/paymentsSavedMethodList'],
            'invoices' => ['$ref' => '#/components/schemas/ledgerInvoiceList'],
            'payments' => ['$ref' => '#/components/schemas/ledgerPaymentList'],
        ], self::references((array) ($schemas['billingAccountSummaryIncluded']['properties'] ?? null)));
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertNotContains($field, $schemas['billingAccountSummary']['required'] ?? [], $field);
        }
    }

    public function test_the_reads_of_an_event_a_program_a_certification_an_item_a_document_and_who_is_calling_carry_their_includes(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $reads = [
            '/api/v1/sessions/{sessionId}' => ['sessionIncluded', ['registrations' => ['listSessionRegistrations', 50, 'registrantList'], 'timeEntries' => ['listSessionTimeEntries', 10, 'timeEntryList'], 'walkInCodes' => ['listWalkInCodes', 10, 'walkInCodeList'], 'signatureRequests' => ['listSessionSignatureRequests', 50, 'signatureRequestList'], 'purchases' => ['listSessionPurchases', 50, 'purchaseList'], 'waitlistEntries' => ['listSessionWaitlistEntries', 100, 'waitlistEntryList'], 'checkInTablets' => ['listSessionCheckInTablets', 200, 'checkInTabletList'], 'accessRecords' => ['listSessionAccessRecords', 25, 'accessRecordList']]],
            '/api/v1/programs/{programId}' => ['programIncluded', ['sessions' => ['listProgramSessions', 20, 'sessionList'], 'directorySyncs' => ['listDirectorySyncs', 50, 'directorySyncList']]],
            '/api/v1/certifications/{certificationId}' => ['certificationIncluded', ['holdings' => ['listCertificationHoldings', 50, 'certificationHoldingList']]],
            '/api/v1/items/{itemId}' => ['itemIncluded', ['units' => ['listItemUnits', 50, 'itemUnitList'], 'waitlistEntries' => ['listItemWaitlistEntries', 200, 'itemWaitlistEntryList']]],
            '/api/v1/documents/{documentId}' => ['documentIncluded', ['versions' => ['listDocumentVersions', 50, 'documentVersionList']]],
        ];
        $schemas = $contract['components']['schemas'] ?? [];
        $this->assertIsArray($schemas);

        foreach ($reads as $path => [$schema, $includes]) {
            $read = $contract['paths'][$path]['get'] ?? null;
            $this->assertIsArray($read, $path);
            $this->assertSame(array_keys($includes), array_keys((array) ($read['x-includable'] ?? null)), $path);
            $this->assertSame(array_column($includes, 0), array_column((array) $read['x-includable'], 'listOperationId'), $path);
            $this->assertSame(array_column($includes, 1), array_column((array) $read['x-includable'], 'size'), $path);
            $this->assertContains('include', array_column((array) ($read['parameters'] ?? []), 'name'), $path);
            $this->assertSame(array_map(static fn (array $include): array => ['$ref' => '#/components/schemas/'.$include[2]], $includes), self::references((array) ($schemas[$schema]['properties'] ?? null)), $path);
        }
        $this->assertSame(['public', []], [$contract['paths']['/api/v1/documents/{documentId}']['get']['x-includable']['versions']['permission'] ?? null, $contract['paths']['/api/v1/documents/{documentId}']['get']['x-includable']['versions']['scopes'] ?? null], 'An include of a public list is public and asks no scope.');
        $current = $contract['paths']['/api/v1/tokens/current']['get'] ?? null;
        $this->assertIsArray($current);
        $this->assertSame(['type' => 'object', 'permission' => 'members.appData.mine.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 2], $current['x-includable']['appData'] ?? null, 'Who is calling carries the app data as one object.');
        $this->assertSame(['appData' => ['$ref' => '#/components/schemas/appData']], self::references((array) ($schemas['currentTokenIncluded']['properties'] ?? null)));
    }

    public function test_an_object_include_is_its_resource_whole_and_has_no_size_and_no_list(): void
    {
        $includes = new RecordIncludes;
        $includes->add(PersonInclude::Messages, static fn (): RecordInclude => new SampleRecordInclude(PersonInclude::Messages, Permission::MessagesMessageView, static fn (): object => new SampleIncludedObject('A note.'), continuedBy: null, size: null, resource: SampleIncludedObject::class));
        $includes->add(PersonInclude::Agreements, fn (): RecordInclude => $this->app->make(PersonAgreementsInclude::class));
        $includes->add(PersonInclude::IdentityChecks, fn (): RecordInclude => $this->app->make(PersonIdentityChecksInclude::class));
        $includes->add(PersonInclude::Affiliations, fn (): RecordInclude => $this->app->make(PersonAffiliationsInclude::class));
        $includes->add(PersonInclude::AccessCards, fn (): RecordInclude => $this->app->make(AccessCardsInclude::class));
        $includes->add(PersonInclude::CertificationHoldings, fn (): RecordInclude => $this->app->make(PersonCertificationHoldingsInclude::class));
        $includes->add(PersonInclude::SignatureRequests, fn (): RecordInclude => $this->app->make(PersonSignatureRequestsInclude::class));
        $this->addPersonListIncludes($includes);
        $this->addCaseIncludes($includes);
        $this->addAccountIncludes($includes);
        $this->addRecordIncludes($includes);
        $this->swap(RecordIncludes::class, $includes);

        $contract = $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);
        $read = $contract['paths']['/api/v1/people/{personId}']['get'] ?? null;
        $this->assertIsArray($read);
        $schemas = $contract['components']['schemas'] ?? null;
        $this->assertIsArray($schemas);

        $this->assertSame(['type' => 'object', 'permission' => 'messages.message.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 1], $read['x-includable']['messages'] ?? null);
        $this->assertSame(['messages' => ['$ref' => '#/components/schemas/sampleIncludedObject']], array_intersect_key(self::references((array) ($schemas['personIncluded']['properties'] ?? null)), ['messages' => true]));
        $this->assertSame(['note'], $schemas['sampleIncludedObject']['required'] ?? null);
    }

    public function test_the_contract_stops_at_a_case_no_part_added_a_list_continued_by_no_operation_and_a_read_and_its_include_field_that_disagree(): void
    {
        $includes = new RecordIncludes;
        $includes->add(PersonInclude::Messages, static fn (): RecordInclude => new SampleRecordInclude(PersonInclude::Messages, Permission::MessagesMessageView, static fn (): object => new \stdClass, continuedBy: 'listNothingAtAll'));

        $this->assertSame([
            'readPerson: the include agreements of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include identityChecks of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include affiliations of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include accessCards of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include certificationHoldings of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include signatureRequests of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include recurringItems of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include signInSessions of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include personalTokens of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include badgeEnrollments of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include registrations of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include noShows of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include note of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include violations of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include requirements of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include registrationBlocks of App\Enums\People\PersonInclude is added by no part',
            'readPerson: the include messages is continued by listNothingAtAll, which is not among the operations written',
        ], array_values(array_filter($this->problems($includes), static fn (string $problem): bool => str_starts_with($problem, 'readPerson: '))));
        $this->assertNotSame([], array_filter($this->problems($includes), static fn (string $problem): bool => str_ends_with($problem, ': the include messages of readPerson is continued by listNothingAtAll, which is no operation that answers a body')), 'The person\'s schema of its includes cannot be written either.');
        $this->assertSame(['readAccount: it takes include, and no include is added for it', 'readSession: it takes include, and no include is added for it', 'readCertification: it takes include, and no include is added for it', 'readDocument: it takes include, and no include is added for it', 'readItem: it takes include, and no include is added for it', 'readPerson: it takes include, and no include is added for it', 'readProgram: it takes include, and no include is added for it', 'readRecoveryCase: it takes include, and no include is added for it', 'readRegistration: it takes include, and no include is added for it', 'readCurrentToken: it takes include, and no include is added for it', 'billingAccountSummaryIncluded, answered by readAccount, has no example', 'certificationIncluded, answered by listCertifications, has no example', 'currentTokenIncluded, answered by readCurrentToken, has no example', 'documentIncluded, answered by createCertificationDocument, has no example', 'itemIncluded, answered by listItems, has no example', 'personIncluded, answered by setPersonChatAccount, has no example', 'programIncluded, answered by setProgramPayArrangement, has no example', 'recoveryCaseDetailIncluded, answered by readRecoveryCase, has no example', 'registrationIncluded, answered by listSessions, has no example', 'sessionIncluded, answered by listSessions, has no example'], $this->problems(new RecordIncludes));
    }

    /**
     * Add the includes of a person's read that the parts of their other lists add, as those parts add them.
     *
     * @param  RecordIncludes  $includes  The includes.
     */
    private function addPersonListIncludes(RecordIncludes $includes): void
    {
        $includes->add(PersonInclude::RecurringItems, fn (): RecordInclude => $this->app->make(PersonRecurringItemsInclude::class));
        $includes->add(PersonInclude::SignInSessions, fn (): RecordInclude => $this->app->make(SignInSessionsInclude::class));
        $includes->add(PersonInclude::PersonalTokens, fn (): RecordInclude => $this->app->make(PersonalTokensInclude::class));
        $includes->add(PersonInclude::BadgeEnrollments, fn (): RecordInclude => $this->app->make(BadgeEnrollmentsInclude::class));
        $includes->add(PersonInclude::Registrations, fn (): RecordInclude => $this->app->make(PersonRegistrationsInclude::class));
        $includes->add(PersonInclude::NoShows, fn (): RecordInclude => $this->app->make(PersonNoShowsInclude::class));
        $includes->add(PersonInclude::Note, fn (): RecordInclude => $this->app->make(PersonNoteInclude::class));
        $includes->add(PersonInclude::Violations, fn (): RecordInclude => $this->app->make(PersonViolationsInclude::class));
        $includes->add(PersonInclude::Requirements, fn (): RecordInclude => $this->app->make(PersonRequirementsInclude::class));
        $includes->add(PersonInclude::RegistrationBlocks, fn (): RecordInclude => $this->app->make(PersonRegistrationBlocksInclude::class));
    }

    /**
     * Add the includes of a session's, a program's, a certification's, an item's and a document's reads, and of the read of who is calling, as their
     * parts add them.
     *
     * @param  RecordIncludes  $includes  The includes.
     */
    private function addRecordIncludes(RecordIncludes $includes): void
    {
        $includes->add(SessionInclude::Registrations, fn (): RecordInclude => $this->app->make(RegistrationsInclude::class));
        $includes->add(SessionInclude::TimeEntries, fn (): RecordInclude => $this->app->make(SessionTimeEntriesInclude::class));
        $includes->add(SessionInclude::WalkInCodes, fn (): RecordInclude => $this->app->make(WalkInCodesInclude::class));
        $includes->add(SessionInclude::SignatureRequests, fn (): RecordInclude => $this->app->make(SessionSignatureRequestsInclude::class));
        $includes->add(SessionInclude::Purchases, fn (): RecordInclude => $this->app->make(SessionPurchasesInclude::class));
        $includes->add(SessionInclude::WaitlistEntries, fn (): RecordInclude => $this->app->make(SessionWaitlistEntriesInclude::class));
        $includes->add(SessionInclude::CheckInTablets, fn (): RecordInclude => $this->app->make(SessionCheckInTabletsInclude::class));
        $includes->add(SessionInclude::AccessRecords, fn (): RecordInclude => $this->app->make(SessionAccessRecordsInclude::class));
        $includes->add(ProgramInclude::Sessions, fn (): RecordInclude => $this->app->make(ProgramSessionsInclude::class));
        $includes->add(ProgramInclude::DirectorySyncs, fn (): RecordInclude => $this->app->make(ProgramDirectorySyncsInclude::class));
        $includes->add(CertificationInclude::Holdings, fn (): RecordInclude => $this->app->make(CertificationHoldingsInclude::class));
        $includes->add(ItemInclude::Units, fn (): RecordInclude => $this->app->make(ItemUnitsInclude::class));
        $includes->add(ItemInclude::WaitlistEntries, fn (): RecordInclude => $this->app->make(ItemWaitlistEntriesInclude::class));
        $includes->add(CurrentTokenInclude::AppData, fn (): RecordInclude => $this->app->make(AppDataInclude::class));
        $includes->add(DocumentInclude::Versions, fn (): RecordInclude => $this->app->make(DocumentVersionsInclude::class));
        $includes->add(RegistrationInclude::Messages, fn (): RecordInclude => $this->app->make(RegistrationMessagesInclude::class));
    }

    /**
     * Add the includes of an account's read as the money parts add them.
     *
     * @param  RecordIncludes  $includes  The includes.
     */
    private function addAccountIncludes(RecordIncludes $includes): void
    {
        $includes->add(AccountInclude::PaymentMethods, fn (): RecordInclude => $this->app->make(AccountPaymentMethodsInclude::class));
        $includes->add(AccountInclude::Invoices, fn (): RecordInclude => $this->app->make(AccountInvoicesInclude::class));
        $includes->add(AccountInclude::Payments, fn (): RecordInclude => $this->app->make(AccountPaymentsInclude::class));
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
        $this->swap(RecordIncludes::class, $includes);
        try {
            $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);
        } catch (ContractError $error) {
            return $error->problems;
        }

        return [];
    }

    /**
     * Each include's schema as the reference it makes, its words left aside: an include says beside its
     * reference what it is.
     *
     * @param  array<array-key, mixed>  $properties  The properties of a record's schema of its includes.
     * @return array<array-key, mixed>
     */
    private static function references(array $properties): array
    {
        return array_map(static fn (mixed $include): mixed => is_array($include) ? array_intersect_key($include, ['$ref' => true]) : $include, $properties);
    }
}
