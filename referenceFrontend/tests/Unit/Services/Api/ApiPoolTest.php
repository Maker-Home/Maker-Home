<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Api;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ApiTransport;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\RespondsTogetherInTurn;
use Tests\Support\ScriptedApi;

/**
 * The generated pool against the generated client: its methods are exactly the client's reads that are
 * not first-party, each taking the same parameters, building the same path, query and headers and
 * reading an answer and a refusal to the same values; and the pool sends what waits once, takes its
 * list off before it sends, and sends what waits when an answer is asked of a call not yet sent.
 */
final class ApiPoolTest extends TestCase
{
    public function test_the_pools_methods_are_the_clients_reads_that_are_not_first_party_with_the_same_parameters(): void
    {
        $reads = self::clientReads();
        $pooled = self::poolMethods();

        $this->assertNotSame([], $reads);
        $this->assertSame(array_keys($reads), array_keys($pooled), 'One pool method for each read of the client that is not first-party, and no other.');
        foreach ($reads as $name => $read) {
            $this->assertSame(self::parameters($read), self::parameters($pooled[$name]), "{$name} takes the client's parameters.");
            $this->assertSame(PendingCall::class, (string) $pooled[$name]->getReturnType());
        }
    }

    public function test_each_pool_method_sends_what_the_clients_sends_and_reads_its_answers_to_the_same_values(): void
    {
        $transport = new class implements ApiTransport
        {
            use RespondsTogetherInTurn;

            /** @var list<array{method: string, path: string, query: array<string, string>, headers: array<string, string>}> The calls sent. */
            public array $sent = [];

            /** The answer every call is given. */
            public Response $response;

            /**
             * Keep the call and give the answer set.
             *
             * @param  string  $method  The HTTP method.
             * @param  string  $path  The path.
             * @param  array<string, string>  $query  The query's fields.
             * @param  array<string, mixed>|string|null  $body  The body.
             * @param  array<string, string>  $headers  The operation's headers.
             */
            #[\Override]
            public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
            {
                $this->sent[] = ['method' => $method, 'path' => $path, 'query' => $query, 'headers' => $headers];

                return $this->response;
            }
        };
        $client = new ApiClient($transport);
        $pool = new ApiPool($transport);
        $canned = ['an answer' => new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], '{}')),
            'a refusal' => new Response(new PsrResponse(404, ['Content-Type' => 'application/json'], '{"error":{"code":"notFound","message":"Not found.","devMessage":"None.","fields":{}}}'))];

        foreach (self::poolMethods() as $name => $method) {
            $arguments = array_map(self::madeUp(...), $method->getParameters());
            foreach ($canned as $what => $response) {
                $transport->response = $response;
                $transport->sent = [];
                $byClient = self::outcome(static fn (): mixed => $client->{$name}(...$arguments));
                $call = $pool->{$name}(...$arguments);
                $this->assertInstanceOf(PendingCall::class, $call);
                $this->assertSame([['method' => 'GET', 'path' => $call->path, 'query' => $call->query, 'headers' => $call->headers]], $transport->sent, "{$name} sends what the client sends.");
                $this->assertSame($name, $call->operationId);
                $call->answered($response);
                $this->assertEquals($byClient, self::outcome(static fn (): mixed => $call->answer()), "{$name} reads {$what} as the client does.");
            }
            $this->assertNotSame('', self::readType($call));
            $this->assertSame(self::successType(new \ReflectionMethod(ApiClient::class, $name)), self::readType($call), "{$name} reads the client's type.");
        }
    }

    public function test_the_pool_sends_what_waits_once_and_a_late_answer_sends_what_waits_alone(): void
    {
        $api = (new ScriptedApi)->always('GET', '/api/v1/health', 200, ['etag' => '"r9ab175cb13a173166d69aa370b9b7681"', 'status' => 'ok']);
        $pool = new ApiPool($api);

        $first = $pool->readHealth();
        $second = $pool->readHealth();
        $pool->send();
        $pool->send();
        $late = $pool->readHealth();
        $late->answer();
        $first->answer();

        $this->assertSame([['readHealth', 'readHealth'], ['readHealth']], $api->sentTogether, 'A round is sent once; an answer asked of a call not yet sent sends it alone; an answer kept is not asked again.');
        $this->assertEquals($first->answer(), $second->answer());
    }

    public function test_a_round_that_throws_is_not_sent_again_by_the_next(): void
    {
        $api = new ScriptedApi;
        $pool = new ApiPool($api);
        $pool->readHealth();

        try {
            $pool->send();
            $this->fail('Nothing is scripted for the call.');
        } catch (\LogicException) {
        }
        $pool->send();

        $this->assertCount(1, $api->sentTogether);
    }

    /**
     * What a read gives: its value, or what it threw, by class and message.
     *
     * @param  \Closure(): mixed  $read  The read.
     */
    private static function outcome(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable $thrown) {
            return [$thrown::class, $thrown->getMessage()];
        }
    }

    /**
     * The client's methods that read and are not first-party, by name, as their documents say.
     *
     * @return array<string, \ReflectionMethod>
     */
    private static function clientReads(): array
    {
        $reads = [];
        foreach ((new \ReflectionClass(ApiClient::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $document = (string) $method->getDocComment();
            if (str_contains($document, '`GET ') && ! str_contains($document, 'first-party only')) {
                $reads[$method->getName()] = $method;
            }
        }
        ksort($reads);

        return $reads;
    }

    /**
     * The pool's methods that give a call, by name.
     *
     * @return array<string, \ReflectionMethod>
     */
    private static function poolMethods(): array
    {
        $methods = [];
        foreach ((new \ReflectionClass(ApiPool::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isConstructor() && $method->getName() !== 'send') {
                $methods[$method->getName()] = $method;
            }
        }
        ksort($methods);

        return $methods;
    }

    /**
     * A method's parameters as plain values: each one's name, type, whether it may be left out and its
     * default.
     *
     * @param  \ReflectionMethod  $method  The method.
     * @return list<array{0: string, 1: string, 2: bool, 3: mixed}>
     */
    private static function parameters(\ReflectionMethod $method): array
    {
        return array_map(static fn (\ReflectionParameter $parameter): array => [
            $parameter->getName(),
            (string) $parameter->getType(),
            $parameter->isOptional(),
            $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
        ], $method->getParameters());
    }

    /**
     * A value made up for a parameter, of its type, given even where it may be left out so that every
     * line of the query is built.
     *
     * @param  \ReflectionParameter  $parameter  The parameter.
     *
     * @throws \LogicException For a type this test cannot make up.
     */
    private static function madeUp(\ReflectionParameter $parameter): mixed
    {
        $type = $parameter->getType();
        $name = $type instanceof \ReflectionNamedType ? $type->getName() : throw new \LogicException("No value is made up for {$parameter->getName()}.");

        return match (true) {
            $name === 'string' => 'a value/'.$parameter->getPosition(),
            $name === 'int' => 7 + $parameter->getPosition(),
            $name === 'float' => 1.5,
            $name === 'bool' => true,
            enum_exists($name) && is_subclass_of($name, \UnitEnum::class) => $name::cases()[0],
            is_a($name, \DateTimeInterface::class, true) => new \DateTimeImmutable,
            default => throw new \LogicException("No value is made up for {$parameter->getName()} of {$name}."),
        };
    }

    /**
     * The type a client method answers on success: its return type with the refusal taken off.
     *
     * @param  \ReflectionMethod  $method  The client's method.
     */
    private static function successType(\ReflectionMethod $method): string
    {
        $type = $method->getReturnType();
        $names = $type instanceof \ReflectionUnionType
            ? array_map(static fn (\ReflectionType $one): string => (string) $one, $type->getTypes())
            : [(string) $type];

        return implode('|', array_values(array_filter($names, static fn (string $name): bool => $name !== Refusal::class)));
    }

    /**
     * The type a pending call's reader of a successful answer declares, which PHP holds it to.
     *
     * @param  PendingCall<mixed>  $call  The call.
     */
    private static function readType(PendingCall $call): string
    {
        $read = (new \ReflectionProperty(PendingCall::class, 'read'))->getValue($call);
        self::assertInstanceOf(\Closure::class, $read);

        return (string) (new \ReflectionFunction($read))->getReturnType();
    }
}
