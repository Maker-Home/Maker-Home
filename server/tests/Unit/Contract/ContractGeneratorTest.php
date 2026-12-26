<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Services\Contract\CatalogueBlock;
use App\Services\Contract\ComposedExamples;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\TypeSchemas;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SchemaRegistry;
use Illuminate\Support\Facades\Route as Routes;
use Tests\Support\Api\RouteWalk;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\People\ReadSketchType;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * The generator writes each operation from what its route, form request and resource classes declare, in a fixed order
 * (API-1, API-2).
 */
final class ContractGeneratorTest extends TestCase
{
    public function test_an_operation_carries_its_four_declarations_its_security_and_its_parameters(): void
    {
        $make = $this->contract()['paths']['/api/v1/sketches']['post'];

        $this->assertSame(['people'], $make['tags']);
        $this->assertSame('Make a sketch', $make['summary']);
        $this->assertSame('makeSketch', $make['operationId']);
        $this->assertSame('members.person.create', $make['x-permission']);
        $this->assertSame('admin', $make['x-rateLimitClass']);
        $this->assertSame('recent', $make['x-reauthentication']);
        $this->assertSame(['everything', 'membersChange'], $make['x-scopes'], 'A narrowed personal token reaches it by its permission\'s area and its method.');
        $this->assertArrayNotHasKey('x-ownRecords', $make);
        $list = $this->contract()['paths']['/api/v1/sketches']['get'];
        $this->assertSame(['x-permission', 'x-builtIn', 'x-rateLimitClass', 'x-reauthentication', 'x-scopes', 'x-ownRecords'], array_values(array_filter(array_keys($list), static fn (int|string $key): bool => str_starts_with((string) $key, 'x-'))), 'A permission held for the caller\'s own records alone says so.');
        $this->assertTrue($list['x-ownRecords']);
        $this->assertSame([['personToken' => []], ['personToken' => [], 'integrationKey' => []], ['integrationKey' => []]], $make['security'], 'A key alone stands for a reauthentication.');
        $this->assertSame([['$ref' => '#/components/parameters/idempotencyKey'], ['$ref' => '#/components/parameters/callerAddress'], ['$ref' => '#/components/parameters/callerKey']], $make['parameters']);
        $this->assertSame(['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/makeSketchRequest']]]], $make['requestBody']);

        $read = $this->contract()['paths']['/api/v1/sketches/{sketchId}']['get'];
        $this->assertSame([['personToken' => []], ['personToken' => [], 'integrationKey' => []], ['integrationKey' => []]], $read['security']);
        $this->assertSame('Read one sketch', $read['summary'], 'A reference into the documents is not a caller\'s.');
    }

    public function test_the_header_after_its_first_sentence_is_the_operations_description(): void
    {
        $make = $this->contract()['paths']['/api/v1/sketches']['post'];
        $read = $this->contract()['paths']['/api/v1/sketches/{sketchId}']['get'];

        $this->assertSame('A body, an idempotency key, refusals of its own and a status of its own.', $make['description']);
        $this->assertSame('Read one sketch', $read['summary'], 'The summary ends at the first colon.');
        $this->assertSame("The one its path names. Its path names a record, as SketchResource says.\n\nA sketch nobody may see is not found.", $read['description'], 'Paragraphs stay apart; a class in brackets is left out and one in the text is named short.');
        $this->assertSame(['tags', 'summary', 'description', 'operationId'], array_slice(array_keys($read), 0, 4));
    }

    public function test_the_answers_follow_the_declarations_and_the_refusals_each_go_under_the_status_of_their_type(): void
    {
        $responses = $this->contract()['paths']['/api/v1/sketches']['post']['responses'];

        $this->assertSame(['201', '400', '401', '403', '409', '413', '422', '429', '500', '503'], array_map('strval', array_keys($responses)));
        $this->assertSame(['$ref' => '#/components/schemas/sketchResource'], $responses['201']['content']['application/json']['schema']);
        $this->assertSame(['Cache-Control', 'MH-Request-Id', 'ETag'], array_keys($responses['201']['headers']), 'A record that carries a tag sends it as ETag.');
        $this->assertSame(['$ref' => '#/components/headers/etag'], $responses['201']['headers']['ETag']);
        $this->assertSame(['$ref' => '#/components/responses/invalidArgument'], $responses['400']);
        $this->assertSame(['permissionMissing', 'scopeExcludes', 'secondFactorNeeded', 'reauthenticationNeeded', 'addressBlocked', 'addressNotAllowed', 'roleHolder'], $responses['403']['x-refusalCodes']);
        $this->assertSame(['idempotencyKeyReused', 'idempotencyKeyInFlight', 'takenByAnother'], $responses['409']['x-refusalCodes'], 'The layer\'s refusals are under the operation that can give them.');
        $this->assertSame(['$ref' => '#/components/responses/requestTooLarge'], $responses['413']);
        $this->assertSame(['$ref' => '#/components/responses/unexpected'], $responses['500']);
        $this->assertSame(['unknownReference'], $responses['422']['x-refusalCodes']);
        $this->assertSame(['$ref' => '#/components/schemas/refusal'], $responses['422']['content']['application/json']['schema']);

        $remove = $this->contract()['paths']['/api/v1/sketches/{sketchId}']['delete']['responses'];
        $this->assertSame(['204', '400', '401', '403', '404', '409', '413', '429', '500', '503'], array_map('strval', array_keys($remove)), 'null|Refusal answers with no body, or a refusal.');
        $this->assertSame(['permissionMissing', 'scopeExcludes', 'secondFactorNeeded', 'addressBlocked', 'addressNotAllowed'], $remove['403']['x-refusalCodes'], 'No reauthentication is asked, so none is refused.');
        $this->assertArrayNotHasKey('content', $remove['204']);
        $this->assertArrayNotHasKey('ETag', $remove['204']['headers'], 'No body, no tag.');
        $this->assertArrayNotHasKey('ETag', $this->contract()['paths']['/api/v1/sketches']['get']['responses']['200']['headers'], 'A page of a list carries no tag of its own.');
        $this->assertSame(['takenByAnother'], $remove['409']['x-refusalCodes']);
    }

    public function test_a_public_operation_with_an_opaque_body_takes_any_caller_and_no_key(): void
    {
        $receive = $this->contract()['paths']['/api/v1/sketchNotices']['post'];

        $this->assertSame([[]], $receive['security']);
        $this->assertSame([], $receive['x-scopes']);
        $this->assertSame(['required' => true, 'content' => ['*/*' => ['x-opaqueBody' => true, 'schema' => ['type' => 'string', 'format' => 'binary']]]], $receive['requestBody']);
        $this->assertSame(['204', '400', '401', '403', '413', '429', '500', '503'], array_map('strval', array_keys($receive['responses'])));
        $this->assertSame(['Cache-Control', 'MH-Request-Id'], array_keys($receive['responses']['204']['headers']), 'A public answer is marked no-store too, as the server sends it.');

        $type = $this->contract()['paths']['/api/v1/sketchTypes/{sketchType}']['get'];
        $this->assertSame([[], ['integrationKey' => []]], $type['security'], 'A public operation without an opaque body takes a key.');
        $this->assertSame(['$ref' => '#/components/responses/noCredential'], $type['responses']['401'], 'A key it takes may be unknown or ended.');
        $this->assertSame(['addressBlocked', 'addressNotAllowed'], $type['responses']['403']['x-refusalCodes']);
    }

    public function test_no_permission_is_for_a_person_only_so_an_operation_that_asks_one_takes_a_key_alone(): void
    {
        /** @var array<string, array<string, mixed>> $permissions */
        $permissions = ContractFiles::read(dirname(base_path()).'/api/openapi.json')['x-catalogues']['permissions'];

        $this->assertSame([], array_keys(array_filter($permissions, static fn (array $entry): bool => array_diff(array_keys($entry), [...RouteWalk::PERMISSION_PLACE, ...RouteWalk::PERMISSION_MARKS]) !== [])), 'No row carries a mark that keeps it from a key.');
        $list = $this->contract()['paths']['/api/v1/sketches']['get'];
        $this->assertSame('members.sketch.view', $list['x-permission']);
        $this->assertSame([['personToken' => []], ['personToken' => [], 'integrationKey' => []], ['integrationKey' => []]], $list['security'], 'A key alone calls it, holding what its permissions allow.');
    }

    public function test_a_catalogue_whose_values_the_catalogue_block_does_not_explain_says_each_in_its_schema(): void
    {
        $schemas = $this->app->make(TypeSchemas::class);
        $registry = new SchemaRegistry;
        $schemas->enum(Relationship::class, $registry);
        $schemas->enum(HookName::class, $registry);
        $written = $registry->all();

        $this->assertSame(count(HookName::cases()), substr_count($written['hookName']['description'], "\n- `"), 'Each hook says what it marks.');
        $this->assertStringNotContainsString("\n- `", $written['relationship']['description'], 'The catalogue block says what each relationship means.');
        $block = $this->app->make(CatalogueBlock::class)->block([]);
        $this->assertArrayHasKey('meaning', $block['relationships']['own']);
        $this->assertArrayNotHasKey('meaning', $block['hooks']['person.created']);
        $this->assertNotSame('', $block['taskLists']['disputes']['task']);
    }

    public function test_the_body_is_the_form_requests_rules_translated_one_by_one(): void
    {
        $this->assertSame([
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['title', 'type'],
            'minProperties' => 3,
            'description' => 'A new sketch.',
            'examples' => [['title' => 'A sketch', 'type' => 'draft', 'shared' => true]],
            'properties' => [
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => 'What the sketch is called.'],
                'note' => ['type' => ['string', 'null'], 'maxLength' => 500, 'minLength' => 1, 'description' => 'What its drawer notes.'],
                'type' => ['$ref' => '#/components/schemas/sketchType'],
                'labels' => ['type' => 'array', 'uniqueItems' => true, 'items' => ['type' => 'string', 'minLength' => 1], 'maxItems' => 5, 'description' => 'Its labels.'],
                'place' => ['$ref' => '#/components/schemas/sketchPlaceInput', 'description' => 'Where it is drawn.'],
                'dueOn' => ['type' => 'string', 'format' => 'date', 'minLength' => 1, 'description' => 'The day it is due.'],
                'link' => ['type' => 'string', 'format' => 'uri', 'minLength' => 1, 'description' => 'Where it is shown.'],
                'contact' => ['type' => 'string', 'format' => 'email', 'minLength' => 1, 'description' => 'Where its drawer is written to.'],
                'code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'minLength' => 1, 'description' => 'Its code of three capitals.'],
                'weights' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'description' => 'How much each part counts.'],
                'shared' => ['type' => 'boolean', 'default' => false, 'description' => 'Whether others see it.'],
                'ratio' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1, 'description' => 'Its width over its height.'],
                'level' => ['type' => 'string', 'enum' => ['low', 'high'], 'description' => 'How hard it is to draw: `low` or `high`.'],
                'extras' => ['type' => 'object', 'x-freeForm' => true, 'additionalProperties' => true, 'description' => 'What its drawer adds, as they write it.'],
            ],
        ], $this->contract()['components']['schemas']['makeSketchRequest']);
        $this->assertSame(['type' => 'object', 'additionalProperties' => false, 'required' => ['room'], 'properties' => [
            'room' => ['type' => 'string', 'maxLength' => 40, 'minLength' => 1, 'description' => 'The room it is drawn in.'],
            'row' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 99, 'description' => 'The row it is drawn in.'],
        ]], $this->contract()['components']['schemas']['sketchPlaceInput'], 'A named input is written once, as its rules say, with what is said of a field inside it.');
    }

    public function test_a_query_is_parameters_and_the_page_fields_are_the_shared_ones(): void
    {
        $this->assertSame([
            ['$ref' => '#/components/parameters/callerAddress'],
            ['$ref' => '#/components/parameters/callerKey'],
            ['name' => 'type', 'in' => 'query', 'required' => false, 'schema' => ['$ref' => '#/components/schemas/sketchType']],
            ['name' => 'search', 'in' => 'query', 'required' => false, 'description' => 'Words to find in a title.', 'schema' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100]],
            ['name' => 'shared', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'boolean']],
            ['$ref' => '#/components/parameters/cursor'],
            ['$ref' => '#/components/parameters/limit'],
            ['$ref' => '#/components/parameters/returnTotalSize'],
        ], $this->contract()['paths']['/api/v1/sketches']['get']['parameters']);
    }

    public function test_a_resource_class_is_a_schema_of_its_typed_properties_and_a_page_a_list_of_it(): void
    {
        $schemas = $this->contract()['components']['schemas'];
        $sketch = [
            'id' => 'Sk3tch01',
            'etag' => ComposedExamples::TAG,
            'title' => 'A sketch',
            'note' => null,
            'type' => 'draft',
            'createdAt' => '2030-01-15T18:00:00Z',
            'dueOn' => '2030-02-01',
            'tags' => [['etag' => ComposedExamples::TAG, 'label' => 'Pencil', 'weight' => 2]],
            'labels' => ['wood shop'],
            'owner' => ['id' => 'Kq7m8sHd', 'etag' => ComposedExamples::TAG, 'name' => 'Example Person'],
            'views' => 12,
            'ratio' => 1.5,
            'shared' => true,
            'parentId' => null,
            'counts' => ['wood shop' => 3],
            'extras' => ['finish' => 'matte'],
            'setting' => 'thin',
        ];

        $this->assertSame([
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['id', 'etag', 'title', 'note', 'type', 'createdAt', 'dueOn', 'tags', 'labels', 'owner', 'views', 'ratio', 'shared', 'parentId', 'counts', 'extras', 'setting'],
            'description' => 'A sketch as an answer: a field of every type an answer can carry.',
            'examples' => [$sketch],
            'properties' => [
                'id' => ['$ref' => '#/components/schemas/id', 'description' => 'The sketch\'s id.'],
                'etag' => ['type' => 'string', 'description' => 'The record\'s version as this caller was given it, as an HTTP entity-tag: it changes when anything the caller is shown changes but a field worked out at each read, and a write that changes the record takes it back in If-Match.'],
                'title' => ['type' => 'string', 'description' => 'Its title.'],
                'note' => ['type' => ['string', 'null'], 'description' => 'What its drawer noted.'],
                'type' => ['$ref' => '#/components/schemas/sketchType', 'description' => 'How far it is.'],
                'createdAt' => ['type' => 'string', 'format' => 'date-time', 'description' => 'When it was started.'],
                'dueOn' => ['type' => 'string', 'format' => 'date', 'description' => 'The day it is due.'],
                'tags' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/sketchTag'], 'description' => 'Its tags.'],
                'labels' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Its labels.'],
                'owner' => ['oneOf' => [['$ref' => '#/components/schemas/sketchOwner'], ['type' => 'null']], 'description' => 'Who drew it.'],
                'views' => ['type' => 'integer', 'description' => 'How often it was looked at.'],
                'ratio' => ['type' => 'number', 'description' => 'Its width over its height.'],
                'shared' => ['type' => 'boolean', 'description' => 'Whether others see it.'],
                'parentId' => ['oneOf' => [['$ref' => '#/components/schemas/id'], ['type' => 'null']], 'description' => 'The sketch it was copied from.'],
                'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'description' => 'How often each room looked at it.'],
                'extras' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'What its drawer added, as they wrote it.'],
                'setting' => ['type' => ['string', 'number', 'boolean', 'null'], 'description' => 'The value its drawer chose.'],
                'source' => ['type' => 'string', 'description' => 'What it was drawn from; left out when it was drawn from nothing.'],
            ],
        ], $schemas['sketchResource'], 'A map, a free-form object, a value of several plain types, a field that may be left out, a nullable person\'s record that is required and written null where it is not given, and the class\'s first sentence.');
        $this->assertSame(['type' => 'string', 'enum' => ['draft', 'final'], 'description' => "How far a sketch is, for the contract's tests.\n\n- `draft`: Still being drawn.\n- `final`: Done."], $schemas['sketchType'], 'An enum says what each of its values means.');
        $this->assertSame([
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['items', 'nextCursor', 'previousCursor'],
            'properties' => [
                'items' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/sketchResource'], 'description' => 'The rows of this page, in the list\'s order.'],
                'nextCursor' => ['type' => ['string', 'null'], 'description' => 'The cursor for the next page. Null on the last page.'],
                'previousCursor' => ['type' => ['string', 'null'], 'description' => 'The cursor for the page before. Null on the first page.'],
                'totalSize' => ['type' => 'integer', 'minimum' => 0, 'description' => 'How many records the list holds for this caller under the filters sent, at most 10,000. Given only where returnTotalSize is sent, and left out where the count was stopped for its time.'],
                'totalSizeIsMore' => ['type' => 'boolean', 'description' => 'Whether the count stopped at 10,000 and the list holds more. Given with totalSize.'],
            ],
            'examples' => [['items' => [array_replace($sketch, ['etag' => ComposedExamples::ROW_TAG])], 'nextCursor' => null, 'previousCursor' => null]],
        ], $schemas['sketchResourceList']);
    }

    public function test_a_persons_record_carries_each_fields_visibility_and_requires_only_what_is_always_there(): void
    {
        $this->assertSame([
            'type' => 'object',
            'additionalProperties' => false,
            'x-personRecord' => true,
            'required' => ['id', 'etag', 'name'],
            'description' => 'The person who drew a sketch: a person\'s record, every field with its visibility class, and the id and the name, which every caller of a sketch sees, always there.',
            'examples' => [['id' => 'Kq7m8sHd', 'etag' => ComposedExamples::TAG, 'name' => 'Example Person']],
            'properties' => [
                'id' => ['$ref' => '#/components/schemas/id', 'description' => 'The person\'s id.'],
                'etag' => ['type' => 'string', 'description' => 'The record\'s version as this caller was given it, as an HTTP entity-tag: it changes when anything the caller is shown changes but a field worked out at each read, and a write that changes the record takes it back in If-Match.'],
                'name' => ['type' => 'string', 'description' => 'The person\'s name.'],
                'email' => ['type' => ['string', 'null'], 'format' => 'email', 'description' => 'Where the person is written to.', 'x-visibility' => 'profile'],
            ],
        ], $this->contract()['components']['schemas']['sketchOwner']);
    }

    public function test_path_parameters_are_shared_by_the_path_an_id_by_rule_and_any_other_by_declaration(): void
    {
        $contract = $this->contract();

        $this->assertSame([['$ref' => '#/components/parameters/sketchId']], $contract['paths']['/api/v1/sketches/{sketchId}']['parameters']);
        $this->assertSame(['name' => 'sketchId', 'in' => 'path', 'required' => true, 'description' => 'The sketch\'s id.', 'schema' => ['$ref' => '#/components/schemas/id']], $contract['components']['parameters']['sketchId']);
        $this->assertSame(['name' => 'sketchType', 'in' => 'path', 'required' => true, 'description' => 'How far the sketches are.', 'schema' => ['$ref' => '#/components/schemas/sketchType']], $contract['components']['parameters']['sketchType']);
    }

    public function test_the_same_code_gives_the_same_bytes_and_a_fixed_order(): void
    {
        $first = $this->bytes();
        $this->refreshApplication();
        $second = $this->bytes();

        $this->assertSame($first, $second);
        $contract = ContractFiles::decode($first);
        $this->assertSame(['openapi', 'info', 'servers', 'x-catalogues', 'x-signInPages', 'tags', 'paths', 'components'], array_keys($contract));
        $this->assertSame(['/api/v1/sketchNotices', '/api/v1/sketchTypes/{sketchType}', '/api/v1/sketches', '/api/v1/sketches/{sketchId}'], array_keys($contract['paths']), 'Within a tag, paths in byte order.');
        $this->assertSame(['parameters', 'get', 'delete'], array_keys($contract['paths']['/api/v1/sketches/{sketchId}']));
        $this->assertSame([['name' => 'people', 'description' => ContractFrame::TAGS['people']['description'], 'x-area' => 'members', 'x-displayName' => 'People']], $contract['tags']);
        $names = array_keys($contract['components']['schemas']);
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
    }

    public function test_each_tag_the_committed_contract_lists_is_one_of_the_frames_with_its_description_area_and_title_in_the_frames_order(): void
    {
        $committed = ContractFiles::decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'));
        $tags = $committed['tags'];
        $this->assertIsArray($tags);
        $this->assertNotSame([], $tags);

        $frame = new ContractFrame;
        $names = [];
        foreach ($tags as $tag) {
            $this->assertIsArray($tag);
            $name = (string) $tag['name'];
            $this->assertSame(
                ['name' => $name, 'description' => $frame->descriptionOf($name), 'x-area' => $frame->areaOf($name)->value, 'x-displayName' => $frame->titleOf($name)],
                $tag,
                $name,
            );
            $names[] = $name;
        }
        $this->assertSame(array_values(array_intersect(array_keys(ContractFrame::TAGS), $names)), $names, 'Only the tags an operation carries, in the frame\'s order.');
    }

    public function test_the_operations_filed_under_another_tag_carry_it_in_the_committed_contract(): void
    {
        $moved = [
            'listClients' => 'clients', 'registerClient' => 'clients', 'readClient' => 'clients', 'changeClient' => 'clients', 'removeClient' => 'clients',
            'setGraceExtension' => 'graceExtensions', 'clearGraceExtension' => 'graceExtensions',
            'refreshPersonFromImport' => 'people', 'readPersonImportRefresh' => 'people',
            'readPaymentSettings' => 'settings',
            'listSessionAccessRecords' => 'registrations',
            'listSessionCheckInTablets' => 'registrations', 'pointCheckInTablet' => 'registrations', 'removeSessionCheckInTablet' => 'registrations', 'createHardwareSignatureRequest' => 'registrations',
            'listPersonSignatureRequests' => 'agreements', 'createPersonSignatureRequest' => 'agreements',
            'correctTimeEntry' => 'instructorPay',
            'readPersonRequirements' => 'people',
            'retryJobQueueItem' => 'system',
            'recordHandedOverMethods' => 'billingSwitch',
            'sendEmailConfirmationLink' => 'people',
            'confirmUnitEmpty' => 'items',
        ];
        $committed = ContractFiles::decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'));
        $carried = [];
        foreach ($committed['paths'] as $item) {
            foreach ($item as $operation) {
                if (is_array($operation) && isset($operation['operationId'], $moved[$operation['operationId']])) {
                    $carried[$operation['operationId']] = $operation['tags'];
                }
            }
        }
        ksort($carried);
        ksort($moved);

        $this->assertSame(array_map(static fn (string $tag): array => [$tag], $moved), $carried);
    }

    public function test_an_operation_whose_tag_the_frame_lacks_is_not_written(): void
    {
        $routes = SampleSketches::register($this->app);

        $this->expectException(ContractError::class);
        $this->expectExceptionMessage('listSketches (GET /api/v1/sketches): its tag people is not one of the contract frame\'s tags');
        $this->app->make(ContractGenerator::class)->generate($routes, new ContractFrame(array_diff_key(ContractFrame::TAGS, ['people' => true])), everyWebhook: false);
    }

    public function test_two_paths_equal_but_for_a_parameters_name_are_not_written(): void
    {
        $routes = SampleSketches::register($this->app);
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use (&$routes): void {
            $routes[] = Routes::put('/sketches/{sketchType}', ReadSketchType::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::PublicReading),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
            ]);
        });

        $this->expectException(ContractError::class);
        $this->expectExceptionMessage("(PUT /api/v1/sketches/{sketchType}): its path /api/v1/sketches/{sketchType} is the path /api/v1/sketches/{sketchId} but for a parameter's name");
        $this->app->make(ContractGenerator::class)->generate($routes, SampleSketches::frame(), everyWebhook: false);
    }

    /**
     * The samples' contract, decoded.
     *
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        static $decoded = [];
        $key = spl_object_id($this->app);

        return $decoded[$key] ??= ContractFiles::decode($this->bytes());
    }

    /**
     * The samples' contract, as bytes, from this test's application.
     */
    private function bytes(): string
    {
        return ContractFiles::encode($this->app->make(ContractGenerator::class)->generate(SampleSketches::register($this->app), SampleSketches::frame(), everyWebhook: false));
    }
}
