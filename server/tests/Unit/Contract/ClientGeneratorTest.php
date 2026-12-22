<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * The reference frontend's client is generated from the contract (docs/design.md API-1, R45): the
 * committed files are what the generator writes, each obeys the standards' typing rules, and the client
 * calls each operation through its transport and reads its answer as typed values.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ClientGeneratorTest extends TestCase
{
    public function test_the_committed_client_is_what_the_contract_generates(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $folder = sys_get_temp_dir().'/client-'.bin2hex(random_bytes(6));

        $this->app->make(ClientGenerator::class)->write(ContractFiles::read($files->contractPath()), $folder);

        $generated = $this->texts($folder);
        $committed = $this->texts($files->clientFolder());
        $this->assertSame(array_keys($generated), array_keys($committed), 'mh api generate writes the client again.');
        foreach ($generated as $name => $text) {
            $this->assertSame($text, $committed[$name], "{$name} is as generated.");
        }
    }

    public function test_every_generated_file_is_typed_and_parses(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $client = $this->app->make(ClientGenerator::class)->files(ContractFiles::read($files->contractPath()));

        $this->assertArrayHasKey('ApiClient.php', $client);
        $this->assertArrayHasKey('ApiTransport.php', $client);
        foreach ($client as $name => $text) {
            $this->assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\ApiClient;\n", $text, $name);
            $tokens = token_get_all($text, TOKEN_PARSE);
            foreach ($tokens as $index => $token) {
                if (is_array($token) && $token[0] === T_FUNCTION) {
                    $this->assertTrue($this->hasDocComment($tokens, $index), "{$name}: the function on line {$token[2]} has a doc comment.");
                }
            }
        }
    }

    public function test_a_catalogue_mark_a_client_reads_is_a_method_of_the_catalogues_enum(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $contract = ContractFiles::read($files->contractPath());
        $contract['x-catalogues']['permissions'] = ['sample.one.read' => ['grantedInGoodStanding' => true], 'sample.two.read' => [], 'sample.three.read' => ['grantedInGoodStanding' => false]];
        // The paths name catalogue values this test replaces, and the table of each operation's permissions is written from them.
        $contract['paths'] = [];

        $enum = $this->app->make(ClientGenerator::class)->files($contract)['PermissionKey.php'];

        $this->assertStringContainsString("    public function grantedInGoodStanding(): bool\n    {\n        return match (\$this) {\n            self::SampleOneRead => true,\n            default => false,\n        };\n    }\n}\n", $enum, 'Only a row that carries the mark answers true; a row without it reads as not having it.');
        $this->assertNotFalse(token_get_all($enum, TOKEN_PARSE));
    }

    public function test_a_text_field_of_a_catalogues_rows_is_a_method_of_its_enum_answering_a_string(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $contract = ContractFiles::read($files->contractPath());
        foreach (array_keys($contract['x-catalogues']['areas']) as $area) {
            $contract['x-catalogues']['areas'][$area] = ['title' => 'The area '.$area];
        }
        foreach (array_keys($contract['x-catalogues']['relationships']) as $relationship) {
            $contract['x-catalogues']['relationships'][$relationship] = $relationship === 'own' ? ['title' => 'Near', 'meaning' => 'Close by.'] : ['meaning' => 'Far off.'];
        }

        $client = $this->app->make(ClientGenerator::class)->files($contract);

        $this->assertStringContainsString("    public function title(): string\n    {\n        return match (\$this) {\n            self::Members => 'The area members',\n            self::Money => 'The area money',\n", $client['Area.php']);
        $this->assertStringContainsString("    public function title(): ?string\n    {\n        return match (\$this) {\n            self::Own => 'Near',\n            default => null,\n        };\n    }\n", $client['Relationship.php'], 'A row without the field answers null.');
        $this->assertNotFalse(token_get_all($client['Relationship.php'], TOKEN_PARSE));
    }

    public function test_a_catalogue_that_is_a_list_of_named_rows_is_an_enum_of_their_names_with_their_fields(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $contract = ContractFiles::read($files->contractPath());
        $contract['x-catalogues']['verbs'] = [['name' => 'publish', 'label' => 'Publish'], ['name' => 'markPosted', 'label' => 'Mark posted']];
        $contract['x-catalogues']['builtInHolders'] = ['signedIn' => ['title' => 'Any signed-in person', 'meaning' => 'Anyone.']];
        // The paths name catalogue values this test replaces, and the table of each operation's permissions is written from them.
        $contract['paths'] = [];

        $client = $this->app->make(ClientGenerator::class)->files($contract);

        $this->assertStringContainsString("enum Verb: string\n{\n    case Publish = 'publish';\n    case MarkPosted = 'markPosted';\n", $client['Verb.php']);
        $this->assertStringContainsString("            self::MarkPosted => 'Mark posted',\n", $client['Verb.php']);
        $this->assertStringContainsString("            self::SignedIn => 'Any signed-in person',\n", $client['BuiltInHolder.php']);
    }

    public function test_a_table_a_client_reads_is_a_class_answering_its_rows_typed_with_the_fields_kept(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $contract = ContractFiles::read($files->contractPath());
        $contract['x-catalogues']['permissionRows'] = [
            ['name' => 'one', 'cells' => ['view' => 'Sees it.'], 'ticks' => [['name' => 'a', 'permissions' => ['x.y.z'], 'heading' => 'Some']]],
            ['name' => 'two', 'cells' => [], 'ticks' => []],
        ];
        $contract['tags'] = [['name' => 'first', 'description' => 'Not kept.', 'x-area' => 'members', 'x-displayName' => 'First']];

        $client = $this->app->make(ClientGenerator::class)->files($contract);

        $this->assertStringContainsString('@return list<array{name: string, cells: array{view?: string}, ticks: list<array{name: string, permissions: list<string>, heading: string}>}>', $client['PermissionRows.php'], 'An empty object or list takes the type of the others, and a field some rows lack is optional.');
        $this->assertStringContainsString("    public static function rows(): array\n", $client['PermissionRows.php']);
        $this->assertStringContainsString("            ['name' => 'first', 'area' => 'members', 'title' => 'First'],\n", $client['ApiTags.php'], 'Each field kept is renamed, and the rest are left out.');
        $this->assertStringContainsString('@return list<array{name: string, area: string, title: string}>', $client['ApiTags.php']);
        $this->assertNotFalse(token_get_all($client['PermissionRows.php'], TOKEN_PARSE));
    }

    public function test_a_client_is_written_from_a_contract_the_code_generates(): void
    {
        $routes = SampleSketches::register($this->app);
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($routes, SampleSketches::frame())));

        $client = $this->app->make(ClientGenerator::class)->files($contract);

        foreach ($client as $name => $text) {
            $this->assertNotSame([], token_get_all($text, TOKEN_PARSE), "{$name} parses.");
        }
        $this->assertStringContainsString('public function makeSketch(MakeSketchRequest $body, ?string $idempotencyKey = null): SketchResource|Refusal', $client['ApiClient.php']);
        $this->assertStringContainsString('public function listSketches(?SketchType $type = null, ?string $search = null, ?bool $shared = null, ?string $cursor = null, ?int $limit = null, ?bool $returnTotalSize = null): SketchResourceList|Refusal', $client['ApiClient.php']);
        $this->assertStringContainsString('public function receiveSketchNotice(string $body, string $contentType): true|Refusal', $client['ApiClient.php']);
        $this->assertStringContainsString('public string|null|Omitted $note = Omitted::Field,', $client['MakeSketchRequest.php']);
        $this->assertStringContainsString('public SketchPlaceInput|Omitted $place = Omitted::Field,', $client['MakeSketchRequest.php'], 'A named input is one class wherever it is sent.');
        $this->assertArrayNotHasKey('MakeSketchRequestPlace.php', $client);
        $this->assertStringContainsString('public ?SketchOwner $owner,', $client['SketchResource.php']);
        $this->assertStringContainsString("case Draft = 'draft';", $client['SketchType.php']);
        $this->assertStringContainsString("\$query['shared'] = \$shared ? 'true' : 'false';", $client['ApiClient.php'], 'A query boolean as the contract writes it.');
        $this->assertStringContainsString('public SketchType|string $type,', $client['SketchResource.php'], 'An answer keeps a value it does not know.');
        $this->assertStringContainsString('type: Decode::case(SketchType::class, Decode::asString(Decode::field($data, \'type\'))),', $client['MakeSketchRequest.php']);
    }

    public function test_the_pool_has_a_method_for_each_read_that_is_not_first_party_and_none_for_a_write(): void
    {
        $routes = SampleSketches::register($this->app);
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($routes, SampleSketches::frame())));
        $client = $this->app->make(ClientGenerator::class)->files($contract);
        $contract['paths']['/api/v1/sketches']['get']['x-firstParty'] = true;
        $firstParty = $this->app->make(ClientGenerator::class)->files($contract);

        $pool = $client['ApiPool.php'];
        $this->assertStringContainsString("    /**\n     * List the sketches.\n", $pool, 'A pool method carries the client method\'s document.');
        $this->assertStringContainsString("     * @return PendingCall<SketchResourceList>\n     */\n    public function listSketches(?SketchType \$type = null, ?string \$search = null, ?bool \$shared = null, ?string \$cursor = null, ?int \$limit = null, ?bool \$returnTotalSize = null): PendingCall\n", $pool);
        $this->assertStringContainsString("            \$query['shared'] = \$shared ? 'true' : 'false';", $pool, 'The query is built by the client method\'s own lines.');
        $this->assertStringContainsString('static fn (Response $response): SketchResourceList => SketchResourceList::fromArray(Decode::asObject($response->object())), $this);', $pool);
        $this->assertStringNotContainsString('function makeSketch(', $pool, 'A write has no pool method.');
        $this->assertStringNotContainsString('function receiveSketchNotice(', $pool);
        $this->assertStringNotContainsString('function listSketches(', $firstParty['ApiPool.php'], 'A first-party read has none.');
        $this->assertSame(substr_count($client['ApiClient.php'], 'function listSketches('), substr_count($firstParty['ApiClient.php'], 'function listSketches('), 'The client keeps every method.');
        $this->assertStringContainsString('public function sendTogether(array $calls): array;', $client['ApiTransport.php']);
        $this->assertStringContainsString('final class PendingCall', $client['PendingCall.php']);
        foreach (['ApiPool.php', 'PendingCall.php', 'ApiTransport.php'] as $name) {
            $this->assertNotSame([], token_get_all($client[$name], TOKEN_PARSE), "{$name} parses.");
        }
    }

    public function test_the_client_calls_through_its_transport_and_reads_typed_answers(): void
    {
        $folder = $this->app->make(ContractFiles::class)->clientFolder();
        $script = sys_get_temp_dir().'/clientRound-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($script, $this->roundTrip($folder));

        $result = Process::run([PHP_BINARY, $script]);

        $this->assertSame('', $result->errorOutput());
        $this->assertSame(0, $result->exitCode(), $result->output());
        $this->assertSame([
            'list' => ['GET', '/api/v1/blockedAddresses', ['limit' => '5'], null],
            'listAnswer' => ['App\\ApiClient\\BlockedAddressList', 'App\\ApiClient\\BlockedAddress', '203.0.113.0/24', 'DateTimeImmutable', null, 'next'],
            'block' => ['POST', '/api/v1/blockedAddresses', [], ['range' => '203.0.113.0/24', 'reason' => 'Too many tries.']],
            'blockAnswer' => 'App\\ApiClient\\BlockedAddress',
            'unblock' => ['DELETE', '/api/v1/blockedAddresses/Kq7m8sHd', [], null],
            'unblockAnswer' => true,
            'refusal' => ['App\\ApiClient\\Refusal', 'notFound', 'notFound'],
            'knownValues' => ['App\\ApiClient\\Channel', 'App\\ApiClient\\MessageState'],
            'unknownValues' => ['carrierPigeon', 'lost'],
            'unknownWrittenBack' => ['carrierPigeon', 'lost'],
            'pooled' => [['GET', '/api/v1/blockedAddresses', ['limit' => '5'], null], 'App\\ApiClient\\BlockedAddressList', '203.0.113.0/24', 'next'],
        ], json_decode($result->output(), true), 'A value an answer\'s enum does not know is kept as it came, the rest is read as before, and a read sent from the pool sends and reads as the client\'s.');
    }

    public function test_a_free_form_value_keeps_its_objects_apart_from_its_lists_when_read_and_sent_back(): void
    {
        $folder = sys_get_temp_dir().'/client-'.bin2hex(random_bytes(6));
        $files = $this->app->make(ContractFiles::class);
        $this->app->make(ClientGenerator::class)->write(ContractFiles::read($files->contractPath()), $folder);
        $script = sys_get_temp_dir().'/clientTree-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($script, $this->treeRoundTrip($folder));

        $result = Process::run([PHP_BINARY, $script]);

        $this->assertSame('', $result->errorOutput());
        $this->assertSame(0, $result->exitCode(), $result->output());
        $this->assertSame(
            ['{}', '{"1":"one","2":"two"}', '{"bands":[{"name":"young","below":13},{}],"empty":{}}'],
            json_decode($result->output(), true)['read'],
            'A value read is JSON\'s own tree, an empty object and one keyed by numbers kept as objects.',
        );
        $this->assertSame([
            '{"value":{}}',
            '{"value":{"1":"one","2":"two"}}',
            '{"value":{"bands":[{"name":"young","below":13},{}],"empty":{}}}',
            '{"patch":{}}',
            '{"patch":{"1":"one","2":"two"}}',
            '{"patch":{"bands":[{"name":"young","below":13},{}],"empty":{}}}',
        ], json_decode($result->output(), true)['sent'], 'What was read is sent back as it was, by setSetting and by changeSetting.');
    }

    /**
     * Whether the doc comment comes right before a function, across its modifiers.
     *
     * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens  The file's tokens.
     * @param  int  $index  Where the function's keyword is.
     */
    private function hasDocComment(array $tokens, int $index): bool
    {
        for ($before = $index - 1; $before >= 0; $before--) {
            $token = $tokens[$before];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_FINAL, T_ABSTRACT], true)) {
                continue;
            }

            return is_array($token) && $token[0] === T_DOC_COMMENT;
        }

        return false;
    }

    /**
     * Every PHP file of a folder, by name.
     *
     * @param  string  $folder  The folder.
     * @return array<string, string>
     */
    private function texts(string $folder): array
    {
        $texts = [];
        foreach (glob($folder.'/*.php') ?: [] as $file) {
            $texts[basename($file)] = (string) file_get_contents($file);
        }
        ksort($texts, SORT_STRING);

        return $texts;
    }

    /**
     * A script, run on its own, that loads a client written to a folder, reads three structured settings'
     * values and sends each back by both operations that take one, printing what it read and what it sent
     * as JSON text.
     *
     * @param  string  $folder  The client's folder.
     */
    private function treeRoundTrip(string $folder): string
    {
        $autoload = var_export(base_path('vendor/autoload.php'), true);
        $clientFolder = var_export($folder, true);

        return <<<PHP
<?php

declare(strict_types=1);

require {$autoload};
spl_autoload_register(static function (string \$class): void {
    if (str_starts_with(\$class, 'App\\\\ApiClient\\\\')) {
        require {$clientFolder}.'/'.substr(\$class, strlen('App\\\\ApiClient\\\\')).'.php';
    }
});

use App\\ApiClient\\ApiClient;
use App\\ApiClient\\ApiTransport;
use App\\ApiClient\\ChangeSettingRequest;
use App\\ApiClient\\SetSettingRequest;
use GuzzleHttp\\Psr7\\Response as Psr7Response;
use Illuminate\\Http\\Client\\Response;

\$transport = new class implements ApiTransport
{
    /** @var list<string> */
    public array \$sent = [];

    /** @var list<Response> */
    public array \$answers = [];

    public function send(string \$method, string \$path, array \$query, array|string|null \$body, array \$headers): Response
    {
        if (\$method !== 'GET') {
            \$this->sent[] = (string) json_encode(\$body, JSON_THROW_ON_ERROR);
        }

        return array_shift(\$this->answers);
    }
    public function sendTogether(array \$calls): array
    {
        \$answers = [];
        foreach (\$calls as \$key => \$call) {
            \$answers[\$key] = \$this->send('GET', \$call->path, \$call->query, null, \$call->headers);
        }

        return \$answers;
    }
};
\$client = new ApiClient(\$transport);
\$values = ['{}', '{"1":"one","2":"two"}', '{"bands":[{"name":"young","below":13},{}],"empty":{}}'];
\$read = [];
foreach (\$values as \$value) {
    \$transport->answers[] = new Response(new Psr7Response(200, ['Content-Type' => 'application/json'], '{"key":"sample","etag":"\\"r0123456789abcdef0123456789abcdef\\"","group":"sysSettings","secret":false,"isSet":true,"type":"structured","keyed":false,"pluginCapability":null,"transportSetting":null,"itemType":null,"value":'.\$value.',"updatedAt":null,"default":{}}'));
    \$read[] = \$client->readSetting('sample')->value;
}
\$answer = new Response(new Psr7Response(200, ['Content-Type' => 'application/json'], '{"key":"sample","etag":"\\"r0123456789abcdef0123456789abcdef\\"","group":"sysSettings","secret":false,"isSet":true,"type":"structured","keyed":false,"pluginCapability":null,"transportSetting":null,"itemType":null,"value":{},"updatedAt":null,"default":{}}'));
foreach (\$read as \$value) {
    \$transport->answers[] = \$answer;
    \$client->setSetting('sample', new SetSettingRequest(\$value), '"r0123456789abcdef0123456789abcdef"');
}
foreach (\$read as \$value) {
    \$transport->answers[] = \$answer;
    \$client->changeSetting('sample', new ChangeSettingRequest(\$value), '"r0123456789abcdef0123456789abcdef"');
}

echo json_encode([
    'read' => array_map(static fn (mixed \$value): string => (string) json_encode(\$value, JSON_THROW_ON_ERROR), \$read),
    'sent' => \$transport->sent,
]);

PHP;
    }

    /**
     * A script, run on its own, that loads the client with a transport answering as the API would, makes
     * calls and prints what was sent and what came back.
     *
     * @param  string  $folder  The client's folder.
     */
    private function roundTrip(string $folder): string
    {
        $autoload = var_export(base_path('vendor/autoload.php'), true);
        $clientFolder = var_export($folder, true);
        $moment = var_export(CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s\Z'), true);

        return <<<PHP
<?php

declare(strict_types=1);

require {$autoload};
spl_autoload_register(static function (string \$class): void {
    if (str_starts_with(\$class, 'App\\\\ApiClient\\\\')) {
        require {$clientFolder}.'/'.substr(\$class, strlen('App\\\\ApiClient\\\\')).'.php';
    }
});

use App\\ApiClient\\ApiClient;
use App\\ApiClient\\ApiTransport;
use App\\ApiClient\\BlockAddressRequest;
use GuzzleHttp\\Psr7\\Response as Psr7Response;
use Illuminate\\Http\\Client\\Response;

\$transport = new class implements ApiTransport
{
    /** @var list<array<mixed>> */
    public array \$sent = [];

    /** @var list<Response> */
    public array \$answers = [];

    public function send(string \$method, string \$path, array \$query, array|string|null \$body, array \$headers): Response
    {
        \$this->sent[] = [\$method, \$path, \$query, \$body];

        return array_shift(\$this->answers);
    }
    public function sendTogether(array \$calls): array
    {
        \$answers = [];
        foreach (\$calls as \$key => \$call) {
            \$answers[\$key] = \$this->send('GET', \$call->path, \$call->query, null, \$call->headers);
        }

        return \$answers;
    }
};
\$answer = static fn (int \$status, ?array \$body): Response => new Response(new Psr7Response(\$status, ['Content-Type' => 'application/json'], \$body === null ? '' : json_encode(\$body)));
\$block = ['id' => 'Kq7m8sHd', 'etag' => '"r0123456789abcdef0123456789abcdef"', 'range' => '203.0.113.0/24', 'reason' => 'Too many tries.', 'blockedByPersonId' => 'Kq7m8sHe', 'createdAt' => {$moment}, 'endsAt' => null];
\$client = new ApiClient(\$transport);

\$transport->answers[] = \$answer(200, ['items' => [\$block], 'nextCursor' => 'next', 'previousCursor' => null]);
\$list = \$client->listBlockedAddresses(limit: 5);
\$transport->answers[] = \$answer(201, \$block);
\$made = \$client->blockAddress(new BlockAddressRequest('203.0.113.0/24', 'Too many tries.'));
\$transport->answers[] = \$answer(204, null);
\$lifted = \$client->unblockAddress('Kq7m8sHd');
\$transport->answers[] = \$answer(404, ['error' => ['code' => 'notFound', 'message' => 'Not found.', 'devMessage' => 'No such block.', 'fields' => []]]);
\$refused = \$client->unblockAddress('Kq7m8sHd');
\$message = static fn (string \$channel, string \$state): array => ['id' => 'Kq7m8sHd', 'etag' => '"r0123456789abcdef0123456789abcdef"', 'person' => ['id' => 'Pq7mZx2N', 'etag' => '"r0123456789abcdef0123456789abcdee"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'notificationKey' => null, 'channel' => \$channel, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'sentAt' => null, 'state' => \$state, 'test' => false, 'broadcast' => null, 'registrationId' => null];
\$known = App\\ApiClient\\MessageRecord::fromArray(\$message('email', 'sent'));
\$unknown = App\\ApiClient\\MessageRecord::fromArray(\$message('carrierPigeon', 'lost'));
\$pool = new App\\ApiClient\\ApiPool(\$transport);
\$transport->answers[] = \$answer(200, ['items' => [\$block], 'nextCursor' => 'next', 'previousCursor' => null]);
\$pending = \$pool->listBlockedAddresses(limit: 5);
\$pool->send();
\$pooled = \$pending->answer();

echo json_encode([
    'list' => \$transport->sent[0],
    'listAnswer' => [get_class(\$list), get_class(\$list->items[0]), \$list->items[0]->range, get_class(\$list->items[0]->createdAt), \$list->items[0]->endsAt, \$list->nextCursor],
    'block' => \$transport->sent[1],
    'blockAnswer' => get_class(\$made),
    'unblock' => \$transport->sent[2],
    'unblockAnswer' => \$lifted,
    'refusal' => [get_class(\$refused), \$refused->error->code, App\\ApiClient\\RefusalCode::from(\$refused->error->code)->value],
    'knownValues' => [get_class(\$known->channel), get_class(\$known->state)],
    'unknownValues' => [\$unknown->channel, \$unknown->state],
    'unknownWrittenBack' => [\$unknown->toArray()['channel'], \$unknown->toArray()['state']],
    'pooled' => [\$transport->sent[4], get_class(\$pooled), \$pooled->items[0]->range, \$pooled->nextCursor],
]);

PHP;
    }
}
