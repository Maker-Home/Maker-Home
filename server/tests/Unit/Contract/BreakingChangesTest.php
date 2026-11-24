<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\BreakingChanges;
use App\Services\Contract\CallerView;
use App\Services\Contract\ContractFiles;
use App\Support\Contract\BreakingChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A change from the released contract that would break a client built on it is found, each type with a
 * pair of small contracts, and a change that only adds is not (docs/design.md API-2, D171). A protection
 * of an operation made weaker is found as well, each of its four with a pair of small contracts.
 */
final class BreakingChangesTest extends TestCase
{
    /**
     * Each type of break: what is changed, and the breaks found.
     *
     * @return array<string, array{0: \Closure(array<string, mixed>): array<string, mixed>, 1: list<string>}>
     */
    public static function breaks(): array
    {
        return [
            'an operation removed' => [static function (array $contract): array {
                unset($contract['paths']['/api/v1/notes/{noteId}']);

                return $contract;
            }, ['removed  readNote (GET /api/v1/notes/{noteId})  operation  released "GET /api/v1/notes/{noteId}"  generated (none)']],
            'an operation renamed' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes/{noteId}']['get']['operationId'] = 'fetchNote';

                return $contract;
            }, ['renamed  readNote (GET /api/v1/notes/{noteId})  operationId  released "readNote"  generated "fetchNote"']],
            'an operation moved to another path' => [static function (array $contract): array {
                $contract['paths']['/api/v1/memos/{noteId}'] = $contract['paths']['/api/v1/notes/{noteId}'];
                unset($contract['paths']['/api/v1/notes/{noteId}']);

                return $contract;
            }, ['removed  readNote (GET /api/v1/notes/{noteId})  operation  released "GET /api/v1/notes/{noteId}"  generated (none)']],
            'an answer field removed' => [static function (array $contract): array {
                unset($contract['components']['schemas']['note']['properties']['text']);
                $contract['components']['schemas']['note']['required'] = ['id', 'type', 'items'];

                return $contract;
            }, [
                'removed  listNotes (GET /api/v1/notes)  responses.200.items[].text  released {"type":["string"]}  generated (none)',
                'removed  readNote (GET /api/v1/notes/{noteId})  responses.200.text  released {"type":["string"]}  generated (none)',
                'removed  addNote (POST /api/v1/notes)  responses.201.text  released {"type":["string"]}  generated (none)',
            ]],
            'an answer field renamed' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['body'] = $contract['components']['schemas']['note']['properties']['text'];
                unset($contract['components']['schemas']['note']['properties']['text']);
                $contract['components']['schemas']['note']['required'] = ['id', 'body', 'type', 'items'];

                return $contract;
            }, [
                'removed  listNotes (GET /api/v1/notes)  responses.200.items[].text  released {"type":["string"]}  generated (none)',
                'removed  readNote (GET /api/v1/notes/{noteId})  responses.200.text  released {"type":["string"]}  generated (none)',
                'removed  addNote (POST /api/v1/notes)  responses.201.text  released {"type":["string"]}  generated (none)',
            ]],
            'an answer field of another type' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['text']['type'] = 'integer';

                return $contract;
            }, [
                'typeChanged  listNotes (GET /api/v1/notes)  responses.200.items[].text  released {"type":["string"]}  generated {"type":["integer"]}',
                'typeChanged  readNote (GET /api/v1/notes/{noteId})  responses.200.text  released {"type":["string"]}  generated {"type":["integer"]}',
                'typeChanged  addNote (POST /api/v1/notes)  responses.201.text  released {"type":["string"]}  generated {"type":["integer"]}',
            ]],
            'an answer field that may now be null' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['text']['type'] = ['string', 'null'];

                return $contract;
            }, [
                'typeChanged  listNotes (GET /api/v1/notes)  responses.200.items[].text  released {"type":["string"]}  generated {"type":["null","string"]}',
                'typeChanged  readNote (GET /api/v1/notes/{noteId})  responses.200.text  released {"type":["string"]}  generated {"type":["null","string"]}',
                'typeChanged  addNote (POST /api/v1/notes)  responses.201.text  released {"type":["string"]}  generated {"type":["null","string"]}',
            ]],
            'an answer field that may now be missing' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['required'] = ['id', 'type', 'items'];

                return $contract;
            }, [
                'madeOptional  listNotes (GET /api/v1/notes)  responses.200.items[].text  released true  generated false',
                'madeOptional  readNote (GET /api/v1/notes/{noteId})  responses.200.text  released true  generated false',
                'madeOptional  addNote (POST /api/v1/notes)  responses.201.text  released true  generated false',
            ]],
            'an input made required' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['required'] = ['text', 'colour'];
                $contract['paths']['/api/v1/notes']['get']['parameters'][0]['required'] = true;

                return $contract;
            }, [
                'madeRequired  listNotes (GET /api/v1/notes)  parameters.query:search  released false  generated true',
                'madeRequired  addNote (POST /api/v1/notes)  body.colour  released false  generated true',
            ]],
            'a required input added' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['pin'] = ['type' => 'boolean'];
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['required'] = ['text', 'pin'];

                return $contract;
            }, ['madeRequired  addNote (POST /api/v1/notes)  body.pin  released false  generated true']],
            'an input removed' => [static function (array $contract): array {
                unset($contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['colour']);

                return $contract;
            }, ['removed  addNote (POST /api/v1/notes)  body.colour  released {"type":["string"],"maxLength":20}  generated (none)']],
            'an input of another type, or accepting less' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['text'] = ['type' => 'string', 'maxLength' => 50];
                $contract['paths']['/api/v1/notes']['get']['parameters'][0]['schema']['type'] = 'integer';

                return $contract;
            }, [
                'typeChanged  listNotes (GET /api/v1/notes)  parameters.query:search  released {"type":["string"]}  generated {"type":["integer"]}',
                'stricter  addNote (POST /api/v1/notes)  body.text.maxLength  released 100  generated 50',
            ]],
            'a value removed from an answer\'s list' => [static function (array $contract): array {
                $contract['components']['schemas']['noteType']['enum'] = ['plain'];

                return $contract;
            }, [
                'enumValueRemoved  listNotes (GET /api/v1/notes)  responses.200.items[].type.enum  released ["plain","urgent"]  generated ["plain"]',
                'enumValueRemoved  readNote (GET /api/v1/notes/{noteId})  responses.200.type.enum  released ["plain","urgent"]  generated ["plain"]',
                'enumValueRemoved  addNote (POST /api/v1/notes)  responses.201.type.enum  released ["plain","urgent"]  generated ["plain"]',
            ]],
            'a value removed from an input\'s list' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['colour'] = ['type' => 'string', 'maxLength' => 20, 'enum' => ['red']];

                return $contract;
            }, ['enumValueRemoved  addNote (POST /api/v1/notes)  body.colour.enum  released (none)  generated ["red"]']],
            'a stricter permission' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['get']['x-permission'] = 'members.person.list';
                $contract['paths']['/api/v1/notes/{noteId}']['get']['x-permission'] = 'members.person.update';

                return $contract;
            }, [
                'stricter  listNotes (GET /api/v1/notes)  x-permission  released "public"  generated "members.person.list"',
                'stricter  readNote (GET /api/v1/notes/{noteId})  x-permission  released "members.person.view"  generated "members.person.update"',
            ]],
            'a scope taken away' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes/{noteId}']['get']['x-scopes'] = ['everything'];

                return $contract;
            }, ['stricter  readNote (GET /api/v1/notes/{noteId})  x-scopes  released ["everything","payLink"]  generated ["everything"]']],
            'a stricter reauthentication' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['x-reauthentication'] = 'each';

                return $contract;
            }, ['stricter  addNote (POST /api/v1/notes)  x-reauthentication  released "recent"  generated "each"']],
            'a field seen by fewer callers' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['text']['x-visibility'] = 'admin';

                return $contract;
            }, [
                'stricter  listNotes (GET /api/v1/notes)  responses.200.items[].text.x-visibility  released (none)  generated "admin"',
                'stricter  readNote (GET /api/v1/notes/{noteId})  responses.200.text.x-visibility  released (none)  generated "admin"',
                'stricter  addNote (POST /api/v1/notes)  responses.201.text.x-visibility  released (none)  generated "admin"',
            ]],
            'a field a row of a list no longer carries' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['text']['x-readAlone'] = true;

                return $contract;
            }, [
                'stricter  listNotes (GET /api/v1/notes)  responses.200.items[].text.x-readAlone  released (none)  generated true',
            ]],
            'a status no longer answered' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['responses']['200'] = $contract['paths']['/api/v1/notes']['post']['responses']['201'];
                unset($contract['paths']['/api/v1/notes']['post']['responses']['201']);

                return $contract;
            }, [
                'statusRemoved  addNote (POST /api/v1/notes)  responses.201  released 201  generated (none)',
            ]],
            'a refusal code gone from its catalogue' => [static function (array $contract): array {
                unset($contract['x-catalogues']['refusalCodes']['takenByAnother']);

                return $contract;
            }, ['enumValueRemoved  x-catalogues  x-catalogues.refusalCodes.takenByAnother  released "takenByAnother"  generated (none)']],
            'a permission key gone from its catalogue' => [static function (array $contract): array {
                unset($contract['x-catalogues']['permissions']['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']);
                $contract['x-catalogues']['areas'] = [];

                return $contract;
            }, [
                'enumValueRemoved  x-catalogues  x-catalogues.areas.members  released "members"  generated (none)',
                'enumValueRemoved  x-catalogues  x-catalogues.permissions.members.person.view  released "members.person.view"  generated (none)',
            ]],
            'a credential no longer taken' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes/{noteId}']['get']['security'] = [['personToken' => []]];

                return $contract;
            }, ['stricter  readNote (GET /api/v1/notes/{noteId})  security  released ["integrationKey","personToken"]  generated ["personToken"]']],
            'a reauthentication outside the catalogue' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['x-reauthentication'] = 'sometimes';

                return $contract;
            }, ['typeChanged  addNote (POST /api/v1/notes)  x-reauthentication  released "recent"  generated "sometimes"']],
            'the values of a map changed' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['counts']['additionalProperties'] = ['type' => 'string'];
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['tags']['additionalProperties'] = ['type' => 'integer'];

                return $contract;
            }, [
                'typeChanged  listNotes (GET /api/v1/notes)  responses.200.items[].counts{}  released {"type":["integer"]}  generated {"type":["string"]}',
                'typeChanged  readNote (GET /api/v1/notes/{noteId})  responses.200.counts{}  released {"type":["integer"]}  generated {"type":["string"]}',
                'typeChanged  addNote (POST /api/v1/notes)  body.tags{}  released {"type":["string"]}  generated {"type":["integer"]}',
                'typeChanged  addNote (POST /api/v1/notes)  responses.201.counts{}  released {"type":["integer"]}  generated {"type":["string"]}',
            ]],
            'an answer map open to any value, an input map no longer' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['counts']['additionalProperties'] = true;
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['extras'] = ['type' => 'object', 'additionalProperties' => ['type' => 'string']];

                return $contract;
            }, [
                'typeChanged  listNotes (GET /api/v1/notes)  responses.200.items[].counts{}  released {"type":["integer"]}  generated true',
                'typeChanged  readNote (GET /api/v1/notes/{noteId})  responses.200.counts{}  released {"type":["integer"]}  generated true',
                'typeChanged  addNote (POST /api/v1/notes)  body.extras{}  released true  generated {"type":["string"]}',
                'typeChanged  addNote (POST /api/v1/notes)  responses.201.counts{}  released {"type":["integer"]}  generated true',
            ]],
            'a body made to carry more of its fields' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['minProperties'] = 2;

                return $contract;
            }, ['stricter  addNote (POST /api/v1/notes)  body.minProperties  released (none)  generated 2']],
            'an operation no longer for own records alone' => [static function (array $contract): array {
                unset($contract['paths']['/api/v1/notes/{noteId}']['get']['x-ownRecords']);

                return $contract;
            }, ['stricter  readNote (GET /api/v1/notes/{noteId})  x-ownRecords  released true  generated false']],
            'an operation made to answer a person the caller may not see as not found' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes/{noteId}']['get']['x-namesPerson'] = ['name'];

                return $contract;
            }, ['stricter  readNote (GET /api/v1/notes/{noteId})  x-namesPerson  released []  generated ["name"]']],
            'a webhook removed' => [static function (array $contract): array {
                unset($contract['webhooks']['noteAdded']);

                return $contract;
            }, ['removed  deliverNote (WEBHOOK noteAdded POST)  webhook  released "WEBHOOK noteAdded POST"  generated (none)']],
            'a header of a webhook removed' => [static function (array $contract): array {
                $contract['webhooks']['noteAdded']['post']['parameters'] = [];

                return $contract;
            }, ['removed  deliverNote (WEBHOOK noteAdded POST)  parameters.header:mh-signature  released {"required":true,"schema":{"type":["string"],"pattern":"^[0-9a-f]{64}$"}}  generated (none)']],
            'a webhook\'s body sending less' => [static function (array $contract): array {
                unset($contract['components']['schemas']['noteDelivery']['properties']['text']);
                $contract['components']['schemas']['noteDelivery']['properties']['at']['format'] = 'date';
                $contract['components']['schemas']['noteDelivery']['required'] = ['at'];

                return $contract;
            }, [
                'typeChanged  deliverNote (WEBHOOK noteAdded POST)  body.at  released {"type":["string"],"format":"date-time"}  generated {"type":["string"],"format":"date"}',
                'removed  deliverNote (WEBHOOK noteAdded POST)  body.text  released {"type":["string"]}  generated (none)',
                'madeOptional  deliverNote (WEBHOOK noteAdded POST)  body.hookId  released true  generated false',
            ]],
            'a named schema renamed' => [static function (array $contract): array {
                $contract['components']['schemas']['noteSort'] = $contract['components']['schemas']['noteType'];
                unset($contract['components']['schemas']['noteType']);
                $contract['components']['schemas']['note']['properties']['type']['$ref'] = '#/components/schemas/noteSort';

                return $contract;
            }, ['removed  components  components.schemas.noteType  released "noteType"  generated (none)']],
            'a permission asking more of whoever holds it' => [static function (array $contract): array {
                $contract['x-catalogues']['permissions']['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view'] = ['area' => 'money', 'level' => 'manage', 'relationships' => ['own'], 'readsPersonalData' => true];
                $contract['x-catalogues']['permissions']['members.person.create']['level'] = 'apart';
                $contract['x-catalogues']['permissions']['members.person.identify', 'members.personList.view']['level'] = 'sometimes';
                unset($contract['x-catalogues']['permissions']['members.person.identify', 'members.personList.view']['heldInGoodStanding']);
                $contract['x-catalogues']['permissions']['members.person.identify', 'members.personList.view']['mayBeLimitedTo'][] = 'course';

                return $contract;
            }, [
                'stricter  x-catalogues  x-catalogues.permissions.members.person.view.area  released "members"  generated "money"',
                'stricter  x-catalogues  x-catalogues.permissions.members.person.view.level  released "view"  generated "manage"',
                'stricter  x-catalogues  x-catalogues.permissions.members.person.view.relationships  released ["own","payer"]  generated ["own"]',
                'stricter  x-catalogues  x-catalogues.permissions.members.person.view.readsPersonalData  released false  generated true',
                'stricter  x-catalogues  x-catalogues.permissions.members.person.create.level  released "manage"  generated "apart"',
                'typeChanged  x-catalogues  x-catalogues.permissions.members.person.list.level  released "view"  generated "sometimes"',
                'stricter  x-catalogues  x-catalogues.permissions.members.person.list.heldInGoodStanding  released true  generated false',
                'stricter  x-catalogues  x-catalogues.permissions.members.person.list.mayBeLimitedTo  released ["mailingList"]  generated ["mailingList","course"]',
            ]],
            'a visibility class seen by fewer, a scope giving less, a limit counted by more, a refusal under another status' => [static function (array $contract): array {
                $contract['x-catalogues']['visibilityClasses']['profile']['seenBy'] = ['relationships' => ['own'], 'permission' => 'members.dateOfBirth.view'];
                $contract['x-catalogues']['scopes']['everything'] = ['carriesRoles' => false, 'canReauthenticate' => false];
                $contract['x-catalogues']['rateLimitClasses']['admin']['countedBy'] = ['caller', 'target'];
                $contract['x-catalogues']['refusalCodes']['takenByAnother']['status'] = 422;

                return $contract;
            }, [
                'stricter  x-catalogues  x-catalogues.visibilityClasses.profile.seenBy.relationships  released ["own","guardian"]  generated ["own"]',
                'stricter  x-catalogues  x-catalogues.visibilityClasses.profile.seenBy.permission  released "members.person.view"  generated "members.dateOfBirth.view"',
                'stricter  x-catalogues  x-catalogues.scopes.everything.carriesRoles  released true  generated false',
                'stricter  x-catalogues  x-catalogues.scopes.everything.canReauthenticate  released true  generated false',
                'stricter  x-catalogues  x-catalogues.rateLimitClasses.admin.countedBy  released ["caller"]  generated ["caller","target"]',
                'typeChanged  x-catalogues  x-catalogues.refusalCodes.takenByAnother.status  released 409  generated 422',
            ]],
            'a sign-in page moved, asking for another query, or gone' => [static function (array $contract): array {
                $contract['x-signInPages']['signIn'] = ['address' => '/signIn/authorize', 'query' => ['clientId' => 'The client.', 'state' => 'A value.'], 'returnsTo' => 'returnAddress', 'returns' => ['state' => 'The value sent.']];
                unset($contract['x-signInPages']['security']);

                return $contract;
            }, [
                'typeChanged  x-signInPages  x-signInPages.signIn.address  released "/oauth/authorize"  generated "/signIn/authorize"',
                'typeChanged  x-signInPages  x-signInPages.signIn.returnsTo  released "redirect_uri"  generated "returnAddress"',
                'removed  x-signInPages  x-signInPages.signIn.query.client_id  released "client_id"  generated (none)',
                'removed  x-signInPages  x-signInPages.signIn.returns.code  released "code"  generated (none)',
                'removed  x-signInPages  x-signInPages.security  released "security"  generated (none)',
            ]],
            'a security scheme sent another way, or with a scope taken' => [static function (array $contract): array {
                $contract['components']['securitySchemes']['integrationKey']['name'] = 'MH-Key';
                $contract['components']['securitySchemes']['personToken']['flows']['authorizationCode']['tokenUrl'] = '/oauth/tokens';
                unset($contract['components']['securitySchemes']['personToken']['flows']['authorizationCode']['scopes']['payLink']);

                return $contract;
            }, [
                'typeChanged  components  components.securitySchemes.integrationKey.name  released "MH-Integration-Key"  generated "MH-Key"',
                'typeChanged  components  components.securitySchemes.personToken.flows.authorizationCode.tokenUrl  released "/oauth/token"  generated "/oauth/tokens"',
                'removed  components  components.securitySchemes.personToken.flows.authorizationCode.scopes.payLink  released "payLink"  generated (none)',
            ]],
            'a security scheme removed' => [static function (array $contract): array {
                unset($contract['components']['securitySchemes']['integrationKey']);

                return $contract;
            }, ['removed  components  components.securitySchemes.integrationKey  released "integrationKey"  generated (none)']],
            'an input\'s default changed, removed or newly given' => [static function (array $contract): array {
                $body = &$contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties'];
                $body['draft']['default'] = false;
                $body['colour']['default'] = 'red';
                unset($body, $contract['paths']['/api/v1/notes']['get']['parameters'][1]['schema']['default']);

                return $contract;
            }, [
                'defaultChanged  listNotes (GET /api/v1/notes)  parameters.query:limit.default  released 50  generated (none)',
                'defaultChanged  addNote (POST /api/v1/notes)  body.colour.default  released (none)  generated "red"',
                'defaultChanged  addNote (POST /api/v1/notes)  body.draft.default  released true  generated false',
            ]],
            'an input list made distinct, and an answer\'s header removed' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['labels']['uniqueItems'] = true;
                unset($contract['paths']['/api/v1/notes']['get']['responses']['429']['headers']['Retry-After']);

                return $contract;
            }, [
                'removed  listNotes (GET /api/v1/notes)  responses.429.headers.retry-after  released "retry-after"  generated (none)',
                'stricter  addNote (POST /api/v1/notes)  body.labels.uniqueItems  released (none)  generated true',
            ]],
            'a relationship made under-18 only, and a hook moved to another area' => [static function (array $contract): array {
                $contract['x-catalogues']['relationships']['payer']['onlyUnder18'] = true;
                $contract['x-catalogues']['hooks']['note.added']['area'] = 'money';

                return $contract;
            }, [
                'stricter  x-catalogues  x-catalogues.relationships.payer.onlyUnder18  released false  generated true',
                'stricter  x-catalogues  x-catalogues.hooks.note.added.area  released "members"  generated "money"',
            ]],
            'a sign-in page returning to another parameter' => [static function (array $contract): array {
                $contract['x-signInPages']['reauthentication']['returnsTo'] = 'backTo';
                $contract['x-signInPages']['reauthentication']['address'] = 'pageAddress';

                return $contract;
            }, [
                'typeChanged  x-signInPages  x-signInPages.reauthentication.address  released "reauthenticationAddress"  generated "pageAddress"',
                'typeChanged  x-signInPages  x-signInPages.reauthentication.returnsTo  released "returnAddress"  generated "backTo"',
            ]],
            'the items of a list changed' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['items']['items']['type'] = 'integer';

                return $contract;
            }, [
                'typeChanged  listNotes (GET /api/v1/notes)  responses.200.items[].items[]  released {"type":["string"]}  generated {"type":["integer"]}',
                'typeChanged  readNote (GET /api/v1/notes/{noteId})  responses.200.items[]  released {"type":["string"]}  generated {"type":["integer"]}',
                'typeChanged  addNote (POST /api/v1/notes)  responses.201.items[]  released {"type":["string"]}  generated {"type":["integer"]}',
            ]],
        ];
    }

    /**
     * @param  \Closure(array<string, mixed>): array<string, mixed>  $change  What is changed in the released contract.
     * @param  list<string>  $found  The breaks found.
     */
    #[DataProvider('breaks')]
    public function test_a_change_that_would_break_a_client_is_found(\Closure $change, array $found): void
    {
        $this->assertSame($found, $this->find(self::released(), $change(self::released())));
    }

    public function test_an_operation_made_to_ask_more_of_the_person_its_path_names_is_stricter_and_one_asking_less_is_not(): void
    {
        $released = self::released();
        $released['paths']['/api/v1/notes/{noteId}']['get']['x-namesPerson'] = ['name'];
        $more = $released;
        $more['paths']['/api/v1/notes/{noteId}']['get']['x-namesPerson'] = ['account', 'name'];
        $less = $released;
        unset($less['paths']['/api/v1/notes/{noteId}']['get']['x-namesPerson']);

        $this->assertSame(['stricter  readNote (GET /api/v1/notes/{noteId})  x-namesPerson  released ["name"]  generated ["account","name"]'], $this->find($released, $more));
        $this->assertSame([], $this->find($released, $less));
    }

    public function test_a_filter_or_an_order_made_to_ask_a_permission_is_stricter_and_one_asking_less_is_looser(): void
    {
        $released = self::released();
        $released['paths']['/api/v1/notes']['get']['parameters'][0]['x-shownWith'] = ['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view'];
        $released['paths']['/api/v1/notes']['get']['parameters'][] = ['name' => 'sort', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['name', '-name']]];
        $more = $released;
        $more['paths']['/api/v1/notes']['get']['parameters'][0]['x-shownWith'] = ['system.role.view'];
        $more['paths']['/api/v1/notes']['get']['parameters'][2]['x-shownWith'] = ['-name' => ['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']];
        $less = $released;
        unset($less['paths']['/api/v1/notes']['get']['parameters'][0]['x-shownWith']);
        $wider = $released;
        $wider['paths']['/api/v1/notes']['get']['parameters'][0]['x-shownWith'] = ['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'system.role.view'];

        $this->assertSame([
            'stricter  listNotes (GET /api/v1/notes)  parameters.query:search.x-shownWith  released ["members.person.view"]  generated ["system.role.view"]',
            'stricter  listNotes (GET /api/v1/notes)  parameters.query:sort.x-shownWith.-name  released (none)  generated ["members.person.view"]',
        ], $this->find($released, $more));
        $this->assertSame([], $this->loosened($released, $more));
        $this->assertSame([], $this->find($released, $less));
        $this->assertSame(['looser  listNotes (GET /api/v1/notes)  parameters.query:search.x-shownWith  released ["members.person.view"]  generated (none)'], $this->loosened($released, $less));
        $this->assertSame([], $this->find($released, $wider));
        $this->assertSame(['looser  listNotes (GET /api/v1/notes)  parameters.query:search.x-shownWith  released ["members.person.view"]  generated ["members.person.view","system.role.view"]'], $this->loosened($released, $wider));
    }

    public function test_an_include_taken_away_or_asking_more_breaks_a_client_and_one_added_or_grown_does_not(): void
    {
        $released = self::released();
        $read = &$released['paths']['/api/v1/notes/{noteId}']['get'];
        $read['parameters'][] = ['name' => 'include', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'pattern' => '^(?:pages)$']];
        $read['x-includable'] = [
            'pages' => ['type' => 'list', 'permission' => 'members.person.view', 'reauthentication' => 'none', 'scopes' => ['everything', 'payLink'], 'statements' => 1, 'size' => 10, 'continuedBy' => 'listNotes'],
            'author' => ['type' => 'object', 'permission' => 'members.person.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 1],
        ];
        unset($read);
        $grown = $released;
        $grown['paths']['/api/v1/notes/{noteId}']['get']['parameters'][1]['schema']['pattern'] = '^(?:pages|tags)(?:,(?:pages|tags))*$';
        $grown['paths']['/api/v1/notes/{noteId}']['get']['x-includable']['pages']['size'] = 20;
        $grown['paths']['/api/v1/notes/{noteId}']['get']['x-includable']['pages']['statements'] = 3;
        $grown['paths']['/api/v1/notes/{noteId}']['get']['x-includable']['author']['scopes'][] = 'payLink';
        $grown['paths']['/api/v1/notes/{noteId}']['get']['x-includable']['tags'] = ['type' => 'object', 'permission' => 'members.person.view', 'reauthentication' => 'recent', 'scopes' => ['everything'], 'statements' => 1];
        $stricter = $released;
        $includes = &$stricter['paths']['/api/v1/notes/{noteId}']['get']['x-includable'];
        unset($includes['author']);
        $includes['pages'] = ['type' => 'list', 'permission' => 'members.person.list', 'reauthentication' => 'recent', 'scopes' => ['everything'], 'statements' => 1, 'size' => 5, 'continuedBy' => 'listPages'];
        unset($includes);

        $this->assertSame([], $this->find($released, $grown), 'An include added, a size grown, a scope added, its cost changed and the pattern of include changed break nobody.');
        $this->assertSame([
            'removed  readNote (GET /api/v1/notes/{noteId})  x-includable.author  released "author"  generated (none)',
            'typeChanged  readNote (GET /api/v1/notes/{noteId})  x-includable.pages.continuedBy  released "listNotes"  generated "listPages"',
            'stricter  readNote (GET /api/v1/notes/{noteId})  x-includable.pages.permission  released "members.person.view"  generated "members.person.list"',
            'stricter  readNote (GET /api/v1/notes/{noteId})  x-includable.pages.scopes  released ["everything","payLink"]  generated ["everything"]',
            'stricter  readNote (GET /api/v1/notes/{noteId})  x-includable.pages.reauthentication  released "none"  generated "recent"',
            'stricter  readNote (GET /api/v1/notes/{noteId})  x-includable.pages.size  released 10  generated 5',
        ], $this->find($released, $stricter));
    }

    /**
     * Each protection made weaker: what is changed, and the line the check fails with.
     *
     * @return array<string, array{0: \Closure(array<string, mixed>): array<string, mixed>, 1: list<string>}>
     */
    public static function loosenings(): array
    {
        return [
            'a permission no longer asked' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes/{noteId}']['get']['x-permission'] = 'public';
                $contract['paths']['/api/v1/notes/{noteId}']['get']['x-scopes'] = [];

                return $contract;
            }, ['looser  readNote (GET /api/v1/notes/{noteId})  x-permission  released "members.person.view"  generated "public"']],
            'a reauthentication lower than it was' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['x-reauthentication'] = 'none';

                return $contract;
            }, ['looser  addNote (POST /api/v1/notes)  x-reauthentication  released "recent"  generated "none"']],
            'a scope that reaches an operation it did not' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['x-scopes'][] = 'payLink';

                return $contract;
            }, ['looser  addNote (POST /api/v1/notes)  x-scopes  released ["everything"]  generated ["everything","payLink"]']],
            'a rate limit class changed' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes/{noteId}']['get']['x-rateLimitClass'] = 'admin';

                return $contract;
            }, ['looser  readNote (GET /api/v1/notes/{noteId})  x-rateLimitClass  released "signedInMember"  generated "admin"']],
            'marked answers counted where they were not' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes/{noteId}']['get']['x-countsMarkedAnswers'] = true;

                return $contract;
            }, ['looser  readNote (GET /api/v1/notes/{noteId})  x-countsMarkedAnswers  released false  generated true']],
        ];
    }

    /**
     * @param  \Closure(array<string, mixed>): array<string, mixed>  $change  What is changed in the released contract.
     * @param  list<string>  $found  The lines the check fails with.
     */
    #[DataProvider('loosenings')]
    public function test_a_protection_made_weaker_fails_the_check_by_the_operation_with_what_it_was_and_is(\Closure $change, array $found): void
    {
        $this->assertSame($found, $this->loosened(self::released(), $change(self::released())));
    }

    public function test_a_permission_changed_to_another_fails_the_check_as_a_stricter_change(): void
    {
        $changed = self::released();
        $changed['paths']['/api/v1/notes/{noteId}']['get']['x-permission'] = 'members.person.list';

        $this->assertSame(['stricter  readNote (GET /api/v1/notes/{noteId})  x-permission  released "members.person.view"  generated "members.person.list"'], $this->find(self::released(), $changed));
    }

    public function test_a_protection_made_stricter_still_fails_as_a_break_and_is_no_loosening(): void
    {
        $stricter = self::released();
        $stricter['paths']['/api/v1/notes']['post']['x-reauthentication'] = 'each';
        $stricter['paths']['/api/v1/notes/{noteId}']['get']['x-scopes'] = ['everything'];

        $this->assertSame([
            'stricter  readNote (GET /api/v1/notes/{noteId})  x-scopes  released ["everything","payLink"]  generated ["everything"]',
            'stricter  addNote (POST /api/v1/notes)  x-reauthentication  released "recent"  generated "each"',
        ], $this->find(self::released(), $stricter));
        $this->assertSame([], $this->loosened(self::released(), $stricter));
    }

    public function test_an_unchanged_contract_loosens_nothing(): void
    {
        $this->assertSame([], $this->loosened(self::released(), self::released()));
    }

    public function test_a_change_that_only_adds_breaks_nobody(): void
    {
        $grown = self::released();
        $grown['paths']['/api/v1/notes/{noteId}']['delete'] = ['operationId' => 'removeNote', 'tags' => ['notes'], 'x-permission' => 'members.person.update',
            'x-rateLimitClass' => 'admin', 'x-reauthentication' => 'none', 'x-scopes' => ['everything'], 'responses' => ['204' => ['description' => 'Done.']]];
        $body = &$grown['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema'];
        $body['properties']['pin'] = ['type' => 'boolean'];
        $body['properties']['colour']['maxLength'] = 40;
        $body['properties']['text']['type'] = ['string', 'null'];
        unset($body);
        $grown['paths']['/api/v1/notes']['get']['parameters'][] = ['name' => 'type', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']];
        $grown['components']['schemas']['note']['properties']['pinned'] = ['type' => 'boolean'];
        $grown['components']['schemas']['note']['required'][] = 'pinned';
        $grown['components']['schemas']['noteType']['enum'][] = 'later';
        $grown['paths']['/api/v1/notes']['post']['x-scopes'][] = 'integration';
        // Made public, as the code writes it: no scope, and no credential needed.
        $grown['paths']['/api/v1/notes/{noteId}']['get']['x-permission'] = 'public';
        $grown['paths']['/api/v1/notes/{noteId}']['get']['x-scopes'] = [];
        $grown['paths']['/api/v1/notes/{noteId}']['get']['security'] = [[], ['integrationKey' => []]];
        $grown['x-catalogues']['refusalCodes']['sameRecord'] = ['status' => 422];
        $grown['x-catalogues']['areas'][] = 'money';
        $grown['paths']['/api/v1/notes']['get']['responses']['429']['x-refusalCodes'] = [];
        $grown['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['tags']['additionalProperties'] = true;
        $grown['paths']['/api/v1/notes']['post']['x-reauthentication'] = 'none';
        $grown['paths']['/api/v1/notes']['post']['responses']['409'] = ['description' => 'Conflict.', 'x-refusalCodes' => ['takenByAnother']];
        $grown['paths']['/api/v1/notes']['post']['x-ownRecords'] = true;
        $grown['webhooks']['noteRemoved'] = $grown['webhooks']['noteAdded'];
        $grown['webhooks']['noteRemoved']['post']['operationId'] = 'deliverRemovedNote';
        $grown['components']['schemas']['noteDelivery']['properties']['by'] = ['type' => 'string'];
        $grown['components']['schemas']['noteDelivery']['required'][] = 'by';
        $grown['components']['schemas']['noteCount'] = ['type' => 'integer'];
        $grown['x-catalogues']['permissions']['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']['level'] = 'none';
        $grown['x-catalogues']['permissions']['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']['relationships'][] = 'guardian';
        $grown['x-catalogues']['permissions']['members.audit.view'] = ['area' => 'members', 'level' => 'view'];
        $grown['x-catalogues']['permissions']['system.globalAdmin']['level'] = 'manage';
        $grown['x-catalogues']['permissions']['members.person.create']['heldInGoodStanding'] = true;
        $grown['x-catalogues']['permissions']['members.person.identify', 'members.personList.view']['mayBeLimitedTo'] = [];
        $grown['x-catalogues']['visibilityClasses']['profile']['seenBy']['relationships'][] = 'child';
        $grown['x-catalogues']['rateLimitClasses']['admin']['countedBy'] = [];
        $grown['x-signInPages']['signIn']['query']['scope'] = 'everything';
        $grown['x-signInPages']['token'] = ['address' => '/oauth/token'];
        $grown['components']['securitySchemes']['personToken']['flows']['authorizationCode']['scopes']['integration'] = 'Another.';
        // Words reworded, beside a value that is a sentence in a contract released before the words had a key of their own.
        $grown['x-signInPages']['reauthentication']['note'] = 'The page\'s address is the reauthenticationAddress the operation answers.';
        $grown['x-signInPages']['older']['returnsTo'] = 'The address the client gave, and its state with it.';
        $grown['x-catalogues']['relationships']['guardian']['onlyUnder18'] = false;
        $grown['x-catalogues']['relationships']['guardian']['meaning'] = 'The caller is a guardian on record.';
        $grown['x-catalogues']['hooks']['note.removed'] = ['area' => 'members'];
        $grown['paths']['/api/v1/notes']['get']['responses']['429']['headers']['X-Other'] = ['schema' => ['type' => 'string']];

        $this->assertSame([], $this->find(self::released(), $grown));
    }

    public function test_a_contract_breaks_nothing_of_itself(): void
    {
        $this->assertSame([], $this->find(self::released(), self::released()));
    }

    public function test_the_committed_contract_breaks_nothing_of_itself(): void
    {
        $committed = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');

        $this->assertSame([], $this->find($committed, $committed));
    }

    /**
     * The breaks found, one a line.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The generated one.
     * @return list<string>
     */
    private function find(array $released, array $generated): array
    {
        return array_map(static fn (BreakingChange $change): string => $change->line(), (new BreakingChanges(new CallerView))->find($released, $generated));
    }

    /**
     * The protections made weaker, one a line.
     *
     * @param  array<string, mixed>  $released  The released contract.
     * @param  array<string, mixed>  $generated  The generated one.
     * @return list<string>
     */
    private function loosened(array $released, array $generated): array
    {
        return array_map(static fn (BreakingChange $change): string => $change->line(), (new BreakingChanges(new CallerView))->loosened($released, $generated));
    }

    /**
     * A small released contract: a list with a query, a read with a path, and an add with a body.
     *
     * @return array<string, mixed>
     */
    private static function released(): array
    {
        $ok = static fn (string $schema): array => ['description' => 'The answer.', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/'.$schema]]]];

        return [
            'openapi' => '3.1.0',
            'x-catalogues' => [
                'areas' => ['members'],
                'permissions' => [
                    'members.person.view' => ['area' => 'members', 'level' => 'view', 'relationships' => ['own', 'payer'], 'readsPersonalData' => false],
                    'members.person.create' => ['area' => 'members', 'level' => 'manage'],
                    'members.person.list' => ['area' => 'members', 'level' => 'view', 'heldInGoodStanding' => true, 'mayBeLimitedTo' => ['mailingList']],
                    'system.globalAdmin' => ['area' => 'system', 'level' => 'apart'],
                ],
                'rateLimitClasses' => ['admin' => ['countedBy' => ['caller']]],
                'scopes' => ['everything' => ['carriesRoles' => true, 'canReauthenticate' => true]],
                'visibilityClasses' => ['profile' => ['seenBy' => ['relationships' => ['own', 'guardian'], 'permission' => 'members.person.view']]],
                'refusalCodes' => ['notFound' => ['status' => 404], 'takenByAnother' => ['status' => 409]],
                'relationships' => ['own' => ['meaning' => 'The caller\'s own.'], 'payer' => ['meaning' => 'The caller pays.'], 'guardian' => ['onlyUnder18' => true, 'meaning' => 'The caller is a guardian.']],
                'hooks' => ['note.added' => ['area' => 'members']],
            ],
            'x-signInPages' => [
                'signIn' => ['address' => '/oauth/authorize', 'query' => ['client_id' => 'The client.', 'state' => 'A value of the client\'s.'], 'returnsTo' => 'redirect_uri', 'returns' => ['code' => 'The code.', 'state' => 'The value sent.']],
                'security' => ['address' => '/signIn/security', 'query' => ['client' => 'The client.'], 'returnsTo' => 'returnAddress'],
                'reauthentication' => ['address' => 'reauthenticationAddress', 'returnsTo' => 'returnAddress', 'note' => 'The address is the reauthenticationAddress an operation answers.'],
                'older' => ['address' => '/signIn/older', 'returnsTo' => 'The address the client gave, with its state.'],
            ],
            'paths' => [
                '/api/v1/notes' => [
                    'get' => ['operationId' => 'listNotes', 'tags' => ['notes'], 'x-permission' => 'public', 'x-rateLimitClass' => 'publicReading', 'x-reauthentication' => 'none', 'x-scopes' => [],
                        'parameters' => [['name' => 'search', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']], ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'default' => 50]]],
                        'responses' => ['200' => $ok('noteList'), '429' => ['description' => 'Over.', 'x-refusalCodes' => ['overLimit'], 'headers' => ['Retry-After' => ['schema' => ['type' => 'integer']]]]]],
                    'post' => ['operationId' => 'addNote', 'tags' => ['notes'], 'x-permission' => 'members.person.create', 'x-rateLimitClass' => 'admin', 'x-reauthentication' => 'recent', 'x-scopes' => ['everything'],
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['text'], 'properties' => [
                            'text' => ['type' => 'string', 'maxLength' => 100],
                            'colour' => ['type' => 'string', 'maxLength' => 20],
                            'tags' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                            'extras' => ['type' => 'object', 'additionalProperties' => true],
                            'draft' => ['type' => 'boolean', 'default' => true],
                            'labels' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ]]]]],
                        'responses' => ['201' => $ok('note'), '400' => ['description' => 'Malformed.', 'x-refusalCodes' => ['malformed']]]],
                ],
                '/api/v1/notes/{noteId}' => [
                    'parameters' => [['name' => 'noteId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                    'get' => ['operationId' => 'readNote', 'tags' => ['notes'], 'x-permission' => 'members.person.view', 'x-rateLimitClass' => 'signedInMember', 'x-reauthentication' => 'none', 'x-scopes' => ['everything', 'payLink'], 'x-ownRecords' => true,
                        'security' => [['personToken' => []], ['integrationKey' => []]],
                        'responses' => ['200' => $ok('note'), '404' => ['description' => 'Not found.', 'x-refusalCodes' => ['notFound']]]],
                ],
            ],
            'webhooks' => [
                'noteAdded' => ['post' => ['operationId' => 'deliverNote', 'tags' => ['notes'], 'security' => [],
                    'parameters' => [['name' => 'MH-Signature', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$']]],
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/noteDelivery']]]],
                    'responses' => ['2XX' => ['description' => 'Delivered.']]]],
            ],
            'components' => [
                'securitySchemes' => [
                    'integrationKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'MH-Integration-Key'],
                    'personToken' => ['type' => 'oauth2', 'flows' => ['authorizationCode' => ['authorizationUrl' => '/oauth/authorize', 'tokenUrl' => '/oauth/token', 'refreshUrl' => '/oauth/token',
                        'scopes' => ['everything' => 'Everything.', 'payLink' => 'A link that pays.']]]],
                ],
                'schemas' => [
                    'note' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id', 'text', 'type', 'items'], 'properties' => [
                        'id' => ['type' => 'string'],
                        'text' => ['type' => 'string'],
                        'type' => ['$ref' => '#/components/schemas/noteType'],
                        'items' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                    ]],
                    'noteType' => ['type' => 'string', 'enum' => ['plain', 'urgent']],
                    'noteList' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['items', 'nextCursor'], 'properties' => [
                        'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/note']],
                        'nextCursor' => ['type' => ['string', 'null']],
                    ]],
                    'noteDelivery' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['hookId', 'text', 'at'], 'properties' => [
                        'hookId' => ['type' => 'string'],
                        'text' => ['type' => 'string'],
                        'at' => ['type' => 'string', 'format' => 'date-time'],
                    ]],
                ]],
        ];
    }
}
