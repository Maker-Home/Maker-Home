<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\SetResponseStatus;
use App\Http\Requests\ApiRequest;
use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\RuleSchemas;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SchemaRegistry;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route as Routes;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\MisplacedSecretRequest;
use Tests\Unit\Contract\Samples\People\SignInSketch;
use Tests\Unit\Contract\Samples\SampleSketches;
use Tests\Unit\Contract\Samples\SignInSketchRequest;

/**
 * What the contract and the generated client carry for signing in on a first-party frontend
 * (docs/design.md API-1, API-13, LOG-3, R269, D200): a secret input is marked in the contract and is a
 * sensitive parameter of the client, the headers the transport states are never a method's arguments, a
 * first-party method says so and hands its transport the markers, and the client holds the reauthentication of
 * every operation. The first-party mark of an operation is written into the sample contract here as the
 * contract writes it, `x-firstParty`.
 */
final class FirstPartyClientTest extends TestCase
{
    public function test_a_secret_input_is_marked_in_the_contract_where_the_rules_declare_it(): void
    {
        $schema = $this->contract()['components']['schemas']['signInSketchRequest'];

        $this->assertTrue($schema['properties']['password']['x-secret']);
        $this->assertSame(['string', 'null'], $schema['properties']['code']['type']);
        $this->assertTrue($schema['properties']['code']['x-secret'], 'A secret that may be null is marked on its outermost schema.');
        $this->assertTrue($schema['properties']['answer']['properties']['response']['x-secret'], 'A key inside an object is marked where it stands.');
        $this->assertArrayNotHasKey('x-secret', $schema['properties']['address']);
        $this->assertArrayNotHasKey('x-secret', $schema['properties']['answer']);
        $this->assertArrayNotHasKey('x-secret', $schema['properties']['answer']['properties']['type']);
    }

    public function test_a_secret_out_of_place_stops_the_generator(): void
    {
        $this->assertSame([
            '%s: a secret names pin, which is not a key its rules declare',
            '%s: the secret password is declared twice',
        ], $this->problems(MisplacedSecretRequest::class, 'POST'));
        $this->assertContains(
            '%s: the secret password travels in a JSON body, and the request takes a query or an opaque body',
            $this->problems(SignInSketchRequest::class, 'GET'),
            'A secret is never put in an address.',
        );
    }

    public function test_a_secret_is_a_sensitive_parameter_of_the_request_class_the_method_and_the_transport(): void
    {
        $client = $this->app->make(ClientGenerator::class)->files($this->contract());

        $this->assertStringContainsString('        #[\SensitiveParameter] public string $password,', $client['SignInSketchRequest.php']);
        $this->assertStringContainsString('        #[\SensitiveParameter] public ?string $code,', $client['SignInSketchRequest.php']);
        $this->assertStringContainsString('        #[\SensitiveParameter] public SignInSketchRequestAnswer|Omitted $answer = Omitted::Field,', $client['SignInSketchRequest.php'], 'An object that holds a secret is one too.');
        $this->assertStringContainsString('        public string $address,', $client['SignInSketchRequest.php']);
        $this->assertStringContainsString('        #[\SensitiveParameter] public string $response,', $client['SignInSketchRequestAnswer.php']);
        $this->assertStringContainsString('        public string|Omitted $type = Omitted::Field,', $client['SignInSketchRequestAnswer.php']);
        $this->assertStringContainsString('public function signInSketch(#[\SensitiveParameter] SignInSketchRequest $body): true|Refusal', $client['ApiClient.php']);
        $this->assertStringContainsString('public function makeSketch(MakeSketchRequest $body, ?string $idempotencyKey = null): SketchResource|Refusal', $client['ApiClient.php']);
        $this->assertStringContainsString('public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response;', $client['ApiTransport.php']);
    }

    public function test_the_headers_the_transport_states_are_never_a_methods_arguments(): void
    {
        $client = $this->app->make(ClientGenerator::class)->files($this->contract());

        $this->assertStringContainsString('public function signInSketch(#[\SensitiveParameter] SignInSketchRequest $body): true|Refusal', $client['ApiClient.php']);
        $this->assertStringNotContainsString('browserSession', $client['ApiClient.php']);
        $this->assertStringNotContainsString('callerDevice', $client['ApiClient.php']);
        $this->assertStringNotContainsString('frontendOrigin', $client['ApiClient.php']);
        $this->assertStringContainsString('?string $idempotencyKey = null', $client['ApiClient.php'], 'A header an operation takes is still an argument.');
    }

    public function test_a_first_party_method_says_so_in_its_words(): void
    {
        $client = $this->app->make(ClientGenerator::class)->files($this->contract())['ApiClient.php'];

        $this->assertStringContainsString("     * `POST /api/v1/sketchSignIns`, first-party only, with the frontend's marked key alone and no person's token.", $client);
        $this->assertStringContainsString("     * `POST /api/v1/sketches`, first-party only, with the frontend's marked key, permission members.person.create.", $client);
        $this->assertStringContainsString('     * `DELETE /api/v1/sketches/{sketchId}`, permission members.sketch.delete.', $client);
        $this->assertStringContainsString('     * `POST /api/v1/sketchNotices`, public.', $client);
    }

    public function test_the_client_hands_its_transport_the_markers_and_keeps_a_secret_out_of_a_trace(): void
    {
        $result = $this->runScript($this->markersScript($this->written($this->contract())));

        $this->assertSame([
            'signIn' => ['POST', '/api/v1/sketchSignIns', ['MH-First-Party' => '1', 'MH-Key-Only' => '1']],
            'make' => ['POST', '/api/v1/sketches', ['Idempotency-Key' => 'once', 'MH-First-Party' => '1']],
            'remove' => ['DELETE', '/api/v1/sketches/Kq7mZx2NvR9tLb4WpY8sHd', []],
            'signInTraced' => 'SensitiveParameterValue',
            'makeTraced' => 'App\\ApiClient\\MakeSketchRequest',
            'passwordAnywhere' => false,
        ], $result, 'A key-only call carries both markers, a first-party call with a token the first, any other none; a secret body is hidden in a trace.');
    }

    public function test_the_client_holds_the_reauthentication_of_every_operation(): void
    {
        $result = $this->runScript($this->reauthenticationsScript($this->written($this->contract())));

        $this->assertSame(['makeSketch' => 'recent', 'removeSketch' => 'none', 'signInSketch' => 'none', 'unknown' => 'OutOfBoundsException'], $result);

        $committed = $this->app->make(ClientGenerator::class)->files(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath()))['OperationReauthentications.php'];
        $this->assertStringContainsString("        'changeOwnPassword' => Reauthentication::Each,", $committed);
        $this->assertStringContainsString("        'assignMembership' => Reauthentication::Recent,", $committed);
        $this->assertStringContainsString("        'listPeople' => Reauthentication::None,", $committed);
    }

    public function test_the_client_calls_with_the_key_alone_exactly_the_operations_whose_security_is_the_key_alone(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $client = $this->app->make(ClientGenerator::class)->files($contract)['ApiClient.php'];
        $keyOnly = [];
        $expected = [];
        foreach ($contract['paths'] as $operations) {
            foreach ($operations as $operation) {
                if (! is_array($operation) || ! isset($operation['operationId'])) {
                    continue;
                }
                $id = (string) $operation['operationId'];
                $start = strpos($client, '    public function '.$id.'(');
                $this->assertNotFalse($start, $id);
                $end = strpos($client, '    public function ', $start + 1);
                $body = substr($client, $start, $end === false ? null : $end - $start);
                $keyOnly[$id] = str_contains($body, 'ApiTransport::KEY_ONLY');
                $expected[$id] = ($operation['x-firstParty'] ?? false) === true && $operation['security'] === [['integrationKey' => []]];
            }
        }

        $this->assertSame($expected, $keyOnly, 'A first-party operation that takes the person\'s token is never called without it.');
        $this->assertFalse($keyOnly['readSignInSecurity'], 'An operation built in for the caller\'s own record alone carries the person\'s token.');
        $this->assertFalse($keyOnly['beginSecondFactorAgain']);
        $this->assertTrue($keyOnly['signInWithPassword']);
    }

    public function test_a_reauthentication_the_catalogue_does_not_hold_stops_the_client(): void
    {
        $contract = $this->contract();
        $contract['paths']['/api/v1/sketches']['post']['x-reauthentication'] = 'sometimes';

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("makeSketch: the reauthentication sometimes is not in the contract's catalogue reauthentication.");
        $this->app->make(ClientGenerator::class)->files($contract);
    }

    public function test_a_second_run_writes_the_same_bytes(): void
    {
        $routes = $this->routes();
        $generator = $this->app->make(ContractGenerator::class);
        $contract = ContractFiles::encode($generator->generate($routes, SampleSketches::frame()));

        $this->assertSame($contract, ContractFiles::encode($generator->generate($routes, SampleSketches::frame())), 'The contract with its secrets is the same bytes each time.');
        $this->assertSame(
            $this->app->make(ClientGenerator::class)->files($this->marked(ContractFiles::decode($contract))),
            (new ClientGenerator)->files($this->marked(ContractFiles::decode($contract))),
            'The client is the same bytes each time.',
        );
    }

    /**
     * The sample contract, marked.
     *
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        return $this->marked(ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->routes(), SampleSketches::frame()))));
    }

    /**
     * The sample operations' routes, with one whose body carries secrets.
     *
     * @return list<Route>
     */
    private function routes(): array
    {
        $routes = SampleSketches::register($this->app);
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use (&$routes): void {
            $routes[] = Routes::post('/sketchSignIns', SignInSketch::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                SetResponseStatus::using(204),
                OperationDeclarations::FIRST_PARTY_ONLY,
            ]);
        });

        return $routes;
    }

    /**
     * A sample contract with the operation that signs in under the key alone, and the one that makes a
     * sketch under the key and a token, marked first-party as the contract marks it, and the first stating
     * the three headers the transport sets.
     *
     * @param  array<string, mixed>  $contract  The decoded contract.
     * @return array<string, mixed>
     */
    private function marked(array $contract): array
    {
        $contract['paths']['/api/v1/sketchSignIns']['post']['x-firstParty'] = true;
        $contract['paths']['/api/v1/sketches']['post']['x-firstParty'] = true;
        foreach (['MH-Browser-Session', 'MH-Caller-Device', 'MH-Frontend-Origin'] as $header) {
            $contract['paths']['/api/v1/sketchSignIns']['post']['parameters'][] = ['name' => $header, 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string']];
        }

        return $contract;
    }

    /**
     * What stops a request's input, with its class written as `%s`.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @param  string  $method  The operation's method.
     * @return list<string>
     */
    private function problems(string $request, string $method): array
    {
        try {
            $this->app->make(RuleSchemas::class)->input($request, $method, new SchemaRegistry(ContractFrame::SCHEMAS));
        } catch (ContractError $error) {
            return array_map(static fn (string $problem): string => str_replace($request, '%s', $problem), $error->problems);
        }
        $this->fail('The input was written into the contract.');
    }

    /**
     * The client of a contract, written to a folder of its own.
     *
     * @param  array<string, mixed>  $contract  The contract.
     */
    private function written(array $contract): string
    {
        $folder = sys_get_temp_dir().'/client-'.bin2hex(random_bytes(6));
        $this->app->make(ClientGenerator::class)->write($contract, $folder);

        return $folder;
    }

    /**
     * Run a script on its own, with a trace's arguments kept, and read what it printed.
     *
     * @param  string  $text  The script.
     * @return array<string, mixed>
     */
    private function runScript(string $text): array
    {
        $script = sys_get_temp_dir().'/firstPartyClient-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($script, $text);

        $result = Process::run([PHP_BINARY, '-d', 'zend.exception_ignore_args=0', $script]);

        $this->assertSame('', $result->errorOutput());
        $this->assertSame(0, $result->exitCode(), $result->output());

        /** @var array<string, mixed> */
        return json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The opening of a script that loads a client written to a folder.
     *
     * @param  string  $folder  The client's folder.
     */
    private function opening(string $folder): string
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

PHP;
    }

    /**
     * A script that calls three operations through a transport that records the headers it is handed,
     * then two through one that fails, and prints what each call handed over, what the trace of each
     * failure holds as the body at the client's method, and whether the client's frames hold the password.
     *
     * @param  string  $folder  The client's folder.
     */
    private function markersScript(string $folder): string
    {
        return $this->opening($folder).<<<'PHP'
use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\MakeSketchRequest;
use App\ApiClient\SignInSketchRequest;
use App\ApiClient\SketchType;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;

$recording = new class implements ApiTransport
{
    /** @var list<array<mixed>> */
    public array $sent = [];

    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        ksort($headers);
        $this->sent[] = [$method, $path, $headers];

        return new Response(new Psr7Response(404, ['Content-Type' => 'application/json'], '{"error":{"code":"notFound","message":"Not found.","devMessage":"The sample answers not found.","fields":[]}}'));
    }
    public function sendTogether(array $calls): array
    {
        throw new LogicException('This script sends no reads together.');
    }
};
$failing = new class implements ApiTransport
{
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        throw new RuntimeException('The server cannot be reached.');
    }
    public function sendTogether(array $calls): array
    {
        throw new LogicException('This script sends no reads together.');
    }
};
$signIn = new SignInSketchRequest('someone@example.org', 'correct horse battery', null);
$make = new MakeSketchRequest('A sketch', SketchType::Draft, shared: true);
$client = new ApiClient($recording);
$client->signInSketch($signIn);
$client->makeSketch($make, 'once');
$client->removeSketch('Kq7mZx2NvR9tLb4WpY8sHd');

$traced = static function (callable $call, string $method): string {
    try {
        $call();
    } catch (RuntimeException $failure) {
        foreach ($failure->getTrace() as $frame) {
            if (($frame['class'] ?? '') === ApiClient::class && $frame['function'] === $method) {
                $argument = $frame['args'][0] ?? null;

                return is_object($argument) ? get_class($argument) : get_debug_type($argument);
            }
        }
    }

    return 'no frame';
};
$failingClient = new ApiClient($failing);
$signInTraced = $traced(static fn () => $failingClient->signInSketch($signIn), 'signInSketch');
$makeTraced = $traced(static fn () => $failingClient->makeSketch($make), 'makeSketch');
$trace = '';
try {
    $failingClient->signInSketch($signIn);
} catch (RuntimeException $failure) {
    $own = array_filter($failure->getTrace(), static fn (array $frame): bool => ($frame['class'] ?? '') === ApiClient::class);
    $trace = print_r(array_map(static fn (array $frame): array => $frame['args'] ?? [], $own), true);
}

echo json_encode([
    'signIn' => $recording->sent[0],
    'make' => $recording->sent[1],
    'remove' => $recording->sent[2],
    'signInTraced' => $signInTraced,
    'makeTraced' => $makeTraced,
    'passwordAnywhere' => str_contains($trace, 'correct horse'),
]);

PHP;
    }

    /**
     * A script that asks the generated table for the reauthentication of three operations and of one the contract
     * does not hold, and prints the answers.
     *
     * @param  string  $folder  The client's folder.
     */
    private function reauthenticationsScript(string $folder): string
    {
        return $this->opening($folder).<<<'PHP'
use App\ApiClient\OperationReauthentications;

$unknown = '';
try {
    OperationReauthentications::of('makeNothing');
} catch (OutOfBoundsException $failure) {
    $unknown = get_class($failure);
}

echo json_encode([
    'makeSketch' => OperationReauthentications::of('makeSketch')->value,
    'removeSketch' => OperationReauthentications::of('removeSketch')->value,
    'signInSketch' => OperationReauthentications::of('signInSketch')->value,
    'unknown' => $unknown,
]);

PHP;
    }
}
