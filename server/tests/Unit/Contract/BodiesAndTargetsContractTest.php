<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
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
use Tests\Unit\Contract\Samples\CountedFormRequest;
use Tests\Unit\Contract\Samples\People\PaySketch;
use Tests\Unit\Contract\Samples\People\PutSketchPicture;
use Tests\Unit\Contract\Samples\People\ReadSketchPicture;
use Tests\Unit\Contract\Samples\People\UnsubscribeSketch;
use Tests\Unit\Contract\Samples\SampleSketches;
use Tests\Unit\Contract\Samples\SketchPictureRequest;
use Tests\Unit\Contract\Samples\SketchUnsubscribeRequest;

/**
 * What the contract and the generated client carry for a file sent as a body, a file answered, a form
 * sent as a body with one field in the query, a limit counted by target, a limit that counts marked
 * answers and an idempotency key an
 * operation is refused without (docs/design.md API-1, API-4, API-10, SEC-7, SEC-17, R47): each is
 * declared on a route or a form request, written by the generator, and carried by the client, which
 * sends and reads each as the server does.
 */
final class BodiesAndTargetsContractTest extends TestCase
{
    public function test_a_file_body_and_a_file_answer_are_binary_in_the_contract(): void
    {
        $paths = $this->contract()['paths'];
        $put = $paths['/api/v1/sketches/{sketchId}/picture']['put'];
        $get = $paths['/api/v1/sketches/{sketchId}/picture']['get'];

        $this->assertSame(['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]], $put['requestBody']['content']);
        $this->assertTrue($put['requestBody']['required']);
        $this->assertSame(['*/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]], $get['responses'][200]['content']);
        $this->assertSame(['Cache-Control', 'MH-Request-Id', 'Content-Disposition', 'X-Content-Type-Options', 'Content-Security-Policy'], array_keys($get['responses'][200]['headers']));
        $this->assertSame(['nosniff'], $get['responses'][200]['headers']['X-Content-Type-Options']['schema']['enum']);
    }

    public function test_a_form_body_is_a_form_of_its_fields_and_the_query_field_is_a_parameter(): void
    {
        $contract = $this->contract();
        $post = $contract['paths']['/api/v1/sketchUnsubscribes']['post'];
        $schema = $contract['components']['schemas']['unsubscribeSketchRequest'];

        $this->assertSame(['application/x-www-form-urlencoded'], array_keys($post['requestBody']['content']));
        $this->assertSame(['List-Unsubscribe'], array_keys($schema['properties']), 'The query field is not in the body.');
        $this->assertSame(['One-Click'], $schema['properties']['List-Unsubscribe']['enum']);
        $query = array_values(array_filter($post['parameters'], static fn (array $parameter): bool => ($parameter['in'] ?? '') === 'query'));
        $this->assertSame([['name' => 'secret', 'in' => 'query', 'required' => true, 'description' => 'The secret of the link the message carried.', 'schema' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,64}$', 'minLength' => 1]]], $query);
    }

    public function test_a_target_and_a_required_key_reach_the_contract(): void
    {
        $paths = $this->contract()['paths'];
        $form = $paths['/api/v1/sketchUnsubscribes']['post'];
        $pay = $paths['/api/v1/sketches/{sketchId}/payments']['post'];
        $put = $paths['/api/v1/sketches/{sketchId}/picture']['put'];

        $this->assertSame(['by' => 'field', 'name' => 'secret'], $form['x-rateLimitTarget']);
        $this->assertSame(['by' => 'caller'], $put['x-rateLimitTarget']);
        $this->assertArrayNotHasKey('x-rateLimitTarget', $pay);
        $this->assertTrue($put['x-countsMarkedResponses'], 'A limit that counts marked answers says so.');
        $this->assertArrayNotHasKey('x-countsMarkedResponses', $pay);
        $this->assertArrayNotHasKey('x-countsMarkedResponses', $form);
        $this->assertSame(['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true], array_intersect_key($pay['parameters'][0], ['name' => true, 'in' => true, 'required' => true]));
        $this->assertSame(KeepIdempotency::KEY_PATTERN, $pay['parameters'][0]['schema']['pattern']);
        $this->assertContains('idempotencyKeyNeeded', $pay['responses'][400]['x-refusalCodes']);
        $this->assertArrayNotHasKey('idempotencyKeyNeeded', array_flip($put['responses'][400]['x-refusalCodes'] ?? []));
    }

    public function test_a_body_type_out_of_place_stops_the_generator(): void
    {
        $this->assertSame(['%s: a file is the body of a PUT or a POST, and its operation is a GET'], $this->problems(SketchPictureRequest::class, 'GET'));
        $this->assertSame([
            '%s: a form is the body of a POST, and its operation is a PUT',
            '%s: only a POST with fields takes a field in its query beside its body, and its operation is a PUT',
        ], $this->problems(SketchUnsubscribeRequest::class, 'PUT'));
        $this->assertSame([
            '%s field count: a form carries text, and the field is not text',
            '%s: InQuery names code, which its rules do not declare at the top of its input',
        ], $this->problems(CountedFormRequest::class, 'POST'));
    }

    public function test_the_client_sends_a_file_a_form_and_a_required_key_and_reads_a_file(): void
    {
        $contract = $this->contract();
        $client = $this->app->make(ClientGenerator::class)->files($contract);

        $this->assertStringContainsString('public function putSketchPicture(string $sketchId, string $file): true|Refusal', $client['ApiClient.php']);
        $this->assertStringContainsString('public function readSketchPicture(string $sketchId): FileAnswer|Refusal', $client['ApiClient.php']);
        $this->assertStringContainsString('public function unsubscribeSketch(UnsubscribeSketchRequest $body, string $secret): true|Refusal', $client['ApiClient.php']);
        $this->assertStringContainsString('public function paySketch(string $sketchId, string $idempotencyKey): true|Refusal', $client['ApiClient.php']);

        $this->assertSame([
            'put' => ['PUT', '/api/v1/sketches/Kq7mZx2NvR9tLb4WpY8sHd/picture', [], 'picture bytes', ['Content-Type' => 'application/octet-stream']],
            'form' => ['POST', '/api/v1/sketchUnsubscribes', ['secret' => 'a secret'], 'List-Unsubscribe=One-Click', ['Content-Type' => 'application/x-www-form-urlencoded']],
            'pay' => ['POST', '/api/v1/sketches/Kq7mZx2NvR9tLb4WpY8sHd/payments', [], null, ['Idempotency-Key' => 'pay-once-for-this-sketch']],
            'read' => ['bytes' => 'picture bytes', 'type' => 'image/png', 'disposition' => 'attachment; filename=picture.png'],
            'notAFile' => 'App\\ApiClient\\UnexpectedAnswer',
        ], $this->runScript($this->callsScript($this->written($contract))));
    }

    /**
     * The sample contract, with the operations of this test beside the sketches.
     *
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        return ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->routes(), SampleSketches::frame())));
    }

    /**
     * The sample operations' routes, with this test's four.
     *
     * @return list<Route>
     */
    private function routes(): array
    {
        $routes = SampleSketches::register($this->app);
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use (&$routes): void {
            $routes[] = Routes::put('/sketches/{sketchId}/picture', PutSketchPicture::class)->middleware([
                CheckPermission::byPath(resource: 'person'),
                RateLimit::countingMarkedResponses(RateLimitClass::Admin),
                CountTarget::caller(),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
            ]);
            $routes[] = Routes::get('/sketches/{sketchId}/picture', ReadSketchPicture::class)->middleware([
                CheckPermission::byPath(resource: 'person'),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
            ]);
            $routes[] = Routes::post('/sketchUnsubscribes', UnsubscribeSketch::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::PublicWriting),
                CountTarget::field('secret'),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
            ]);
            $routes[] = Routes::post('/sketches/{sketchId}/payments', PaySketch::class)->middleware([
                CheckPermission::byPath(resource: 'person'),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
                KeepIdempotency::class,
                RequireIdempotencyKey::class,
            ]);
        });

        return $routes;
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
     * Run a script on its own and read what it printed.
     *
     * @param  string  $text  The script.
     * @return array<string, mixed>
     */
    private function runScript(string $text): array
    {
        $script = sys_get_temp_dir().'/bodiesClient-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($script, $text);

        $result = Process::run([PHP_BINARY, $script]);

        $this->assertSame('', $result->errorOutput());
        $this->assertSame(0, $result->exitCode(), $result->output());

        /** @var array<string, mixed> */
        return json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * A script that loads a client written to a folder, calls four operations through a transport that
     * records what it is handed and answers what the server would, and prints what each call handed over
     * and what the file read came back as.
     *
     * @param  string  $folder  The client's folder.
     */
    private function callsScript(string $folder): string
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

PHP.<<<'PHP'
use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\UnexpectedAnswer;
use App\ApiClient\UnsubscribeSketchRequest;
use App\ApiClient\UnsubscribeSketchRequestListUnsubscribe;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;

$recording = new class implements ApiTransport
{
    /** @var list<array<mixed>> */
    public array $sent = [];

    public bool $plain = false;

    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $this->sent[] = [$method, $path, $query, $body, $headers];
        if ($method === 'GET') {
            return new Response(new Psr7Response(200, $this->plain ? ['Content-Type' => 'image/png'] : ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename=picture.png'], "picture bytes"));
        }

        return new Response(new Psr7Response(204));
    }
    public function sendTogether(array $calls): array
    {
        throw new LogicException('This script sends no reads together.');
    }
};
$client = new ApiClient($recording);
$client->putSketchPicture('Kq7mZx2NvR9tLb4WpY8sHd', "picture bytes");
$client->unsubscribeSketch(new UnsubscribeSketchRequest(UnsubscribeSketchRequestListUnsubscribe::OneClick), 'a secret');
$client->paySketch('Kq7mZx2NvR9tLb4WpY8sHd', 'pay-once-for-this-sketch');
$file = $client->readSketchPicture('Kq7mZx2NvR9tLb4WpY8sHd');
$recording->plain = true;
$notAFile = '';
try {
    $client->readSketchPicture('Kq7mZx2NvR9tLb4WpY8sHd');
} catch (UnexpectedAnswer $failure) {
    $notAFile = get_class($failure);
}

echo json_encode([
    'put' => $recording->sent[0],
    'form' => $recording->sent[1],
    'pay' => $recording->sent[2],
    'read' => ['bytes' => $file->bytes, 'type' => $file->mediaType, 'disposition' => $file->disposition],
    'notAFile' => $notAFile,
]);

PHP;
    }
}
