<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\BreakingChanges;
use App\Services\Contract\CallerView;
use App\Support\Contract\BreakingChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A change from the released contract that would break a client built on it is found, each kind with a
 * pair of small contracts, and a change that only adds is not (docs/design.md API-2, D171).
 */
final class BreakingChangesTest extends TestCase
{
    /**
     * Each kind of break: what is changed, and the breaks found.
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
                $contract['components']['schemas']['note']['required'] = ['id', 'kind', 'items'];

                return $contract;
            }, [
                'removed  listNotes (GET /api/v1/notes)  responses.200.items[].text  released {"type":["string"]}  generated (none)',
                'removed  readNote (GET /api/v1/notes/{noteId})  responses.200.text  released {"type":["string"]}  generated (none)',
                'removed  addNote (POST /api/v1/notes)  responses.201.text  released {"type":["string"]}  generated (none)',
            ]],
            'an answer field renamed' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['body'] = $contract['components']['schemas']['note']['properties']['text'];
                unset($contract['components']['schemas']['note']['properties']['text']);
                $contract['components']['schemas']['note']['required'] = ['id', 'body', 'kind', 'items'];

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
                $contract['components']['schemas']['note']['required'] = ['id', 'kind', 'items'];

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
                $contract['components']['schemas']['noteKind']['enum'] = ['plain'];

                return $contract;
            }, [
                'enumValueRemoved  listNotes (GET /api/v1/notes)  responses.200.items[].kind.enum  released ["plain","urgent"]  generated ["plain"]',
                'enumValueRemoved  readNote (GET /api/v1/notes/{noteId})  responses.200.kind.enum  released ["plain","urgent"]  generated ["plain"]',
                'enumValueRemoved  addNote (POST /api/v1/notes)  responses.201.kind.enum  released ["plain","urgent"]  generated ["plain"]',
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
            }, ['stricter  readNote (GET /api/v1/notes/{noteId})  x-scopes  released ["everything","personalToken"]  generated ["everything"]']],
            'a stricter fresh proof' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['x-freshProof'] = 'each';

                return $contract;
            }, ['stricter  addNote (POST /api/v1/notes)  x-freshProof  released "recent"  generated "each"']],
            'a field seen by fewer callers' => [static function (array $contract): array {
                $contract['components']['schemas']['note']['properties']['text']['x-visibility'] = 'admin';

                return $contract;
            }, [
                'stricter  listNotes (GET /api/v1/notes)  responses.200.items[].text.x-visibility  released (none)  generated "admin"',
                'stricter  readNote (GET /api/v1/notes/{noteId})  responses.200.text.x-visibility  released (none)  generated "admin"',
                'stricter  addNote (POST /api/v1/notes)  responses.201.text.x-visibility  released (none)  generated "admin"',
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
                unset($contract['x-catalogues']['permissions']['members.person.view']);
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
            'a fresh proof outside the catalogue' => [static function (array $contract): array {
                $contract['paths']['/api/v1/notes']['post']['x-freshProof'] = 'sometimes';

                return $contract;
            }, ['typeChanged  addNote (POST /api/v1/notes)  x-freshProof  released "recent"  generated "sometimes"']],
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

    public function test_a_change_that_only_adds_breaks_nobody(): void
    {
        $grown = self::released();
        $grown['paths']['/api/v1/notes/{noteId}']['delete'] = ['operationId' => 'removeNote', 'tags' => ['notes'], 'x-permission' => 'members.person.update',
            'x-rateLimitClass' => 'admin', 'x-freshProof' => 'none', 'x-scopes' => ['everything'], 'responses' => ['204' => ['description' => 'Done.']]];
        $body = &$grown['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema'];
        $body['properties']['pin'] = ['type' => 'boolean'];
        $body['properties']['colour']['maxLength'] = 40;
        $body['properties']['text']['type'] = ['string', 'null'];
        unset($body);
        $grown['paths']['/api/v1/notes']['get']['parameters'][] = ['name' => 'kind', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']];
        $grown['components']['schemas']['note']['properties']['pinned'] = ['type' => 'boolean'];
        $grown['components']['schemas']['note']['required'][] = 'pinned';
        $grown['components']['schemas']['noteKind']['enum'][] = 'later';
        $grown['paths']['/api/v1/notes']['post']['x-scopes'][] = 'integration';
        // Made public, as the code writes it: no scope, and no credential needed.
        $grown['paths']['/api/v1/notes/{noteId}']['get']['x-permission'] = 'public';
        $grown['paths']['/api/v1/notes/{noteId}']['get']['x-scopes'] = [];
        $grown['paths']['/api/v1/notes/{noteId}']['get']['security'] = [[], ['integrationKey' => []]];
        $grown['x-catalogues']['refusalCodes']['sameRecord'] = ['status' => 422];
        $grown['x-catalogues']['areas'][] = 'money';
        $grown['paths']['/api/v1/notes']['get']['responses']['429']['x-refusalCodes'] = [];
        $grown['paths']['/api/v1/notes']['post']['requestBody']['content']['application/json']['schema']['properties']['tags']['additionalProperties'] = true;
        $grown['paths']['/api/v1/notes']['post']['x-freshProof'] = 'none';
        $grown['paths']['/api/v1/notes']['post']['responses']['409'] = ['description' => 'Conflict.', 'x-refusalCodes' => ['takenByAnother']];

        $this->assertSame([], $this->find(self::released(), $grown));
    }

    public function test_a_contract_breaks_nothing_of_itself(): void
    {
        $this->assertSame([], $this->find(self::released(), self::released()));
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
                'permissions' => ['members.person.view' => ['area' => 'members'], 'members.person.create' => ['area' => 'members']],
                'refusalCodes' => ['notFound' => ['status' => 404], 'takenByAnother' => ['status' => 409]],
            ],
            'paths' => [
                '/api/v1/notes' => [
                    'get' => ['operationId' => 'listNotes', 'tags' => ['notes'], 'x-permission' => 'public', 'x-rateLimitClass' => 'publicReading', 'x-freshProof' => 'none', 'x-scopes' => [],
                        'parameters' => [['name' => 'search', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']]],
                        'responses' => ['200' => $ok('noteList'), '429' => ['description' => 'Over.', 'x-refusalCodes' => ['overLimit']]]],
                    'post' => ['operationId' => 'addNote', 'tags' => ['notes'], 'x-permission' => 'members.person.create', 'x-rateLimitClass' => 'admin', 'x-freshProof' => 'recent', 'x-scopes' => ['everything'],
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['text'], 'properties' => [
                            'text' => ['type' => 'string', 'maxLength' => 100],
                            'colour' => ['type' => 'string', 'maxLength' => 20],
                            'tags' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                            'extras' => ['type' => 'object', 'additionalProperties' => true],
                        ]]]]],
                        'responses' => ['201' => $ok('note'), '400' => ['description' => 'Malformed.', 'x-refusalCodes' => ['malformed']]]],
                ],
                '/api/v1/notes/{noteId}' => [
                    'parameters' => [['name' => 'noteId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                    'get' => ['operationId' => 'readNote', 'tags' => ['notes'], 'x-permission' => 'members.person.view', 'x-rateLimitClass' => 'signedInMember', 'x-freshProof' => 'none', 'x-scopes' => ['everything', 'personalToken'],
                        'security' => [['personToken' => []], ['integrationKey' => []]],
                        'responses' => ['200' => $ok('note'), '404' => ['description' => 'Not found.', 'x-refusalCodes' => ['notFound']]]],
                ],
            ],
            'components' => ['schemas' => [
                'note' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id', 'text', 'kind', 'items'], 'properties' => [
                    'id' => ['type' => 'string'],
                    'text' => ['type' => 'string'],
                    'kind' => ['$ref' => '#/components/schemas/noteKind'],
                    'items' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                ]],
                'noteKind' => ['type' => 'string', 'enum' => ['plain', 'urgent']],
                'noteList' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['items', 'nextCursor'], 'properties' => [
                    'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/note']],
                    'nextCursor' => ['type' => ['string', 'null']],
                ]],
            ]],
        ];
    }
}
