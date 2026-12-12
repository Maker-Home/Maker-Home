<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use Illuminate\Http\Client\Response;

/**
 * A transport that answers each call with the next status and body a test gives, and records the calls.
 *
 * An answer given with headers as its third part carries them, as the server's does: on a call marked
 * first-party, the browser's handle it gives reaches the holder of the handle as a real answer's would,
 * and the call's headers are recorded with the handle it sent ({@see ScriptedHeaders}).
 */
final class FakeApiTransport implements ApiTransport
{
    use RespondsTogetherInTurn;

    /** @var list<array{method: string, path: string}> The calls made, in order. */
    public array $calls = [];

    /** @var list<array{query: array<string, string>, body: array<string, mixed>|string|null}> What each call sent, in the order the calls were made. */
    public array $sent = [];

    /** @var list<array<string, string>> The headers each call sent, in the order the calls were made: the operation's own, markers included, and the browser's handle on a first-party call. */
    public array $headers = [];

    /** The holder of the browser's handle a test named; null for the application's. */
    private ?BrowserHandle $handle = null;

    /**
     * @param  list<array{0: int, 1: string, 2?: array<string, string>}>  $answers  Each answer's status,
     *                                                                              JSON body and any headers.
     */
    public function __construct(private array $answers = []) {}

    /**
     * Keep the handles answers give in this holder, and send the one it holds, in place of the
     * application's: for a test that builds its own holder.
     *
     * @param  BrowserHandle  $handle  The holder.
     */
    public function keepingHandlesIn(BrowserHandle $handle): self
    {
        $this->handle = $handle;

        return $this;
    }

    /**
     * Record the call and give the next answer.
     *
     * On a call marked first-party its headers are recorded with the handle it sent, and the handle its
     * answer gives is kept ({@see ScriptedHeaders}).
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  The body.
     * @param  array<string, string>  $headers  The operation's headers.
     *
     * @throws \LogicException When the test scripted no more answers.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $this->calls[] = ['method' => $method, 'path' => $path];
        $this->sent[] = ['query' => $query, 'body' => $body];
        $this->headers[] = ScriptedHeaders::sent($headers, $this->handle);
        $answer = array_shift($this->answers) ?? throw new \LogicException('The fake transport was called more than it was scripted for.');

        return ScriptedHeaders::respond($headers, $this->handle, $answer[0], $answer[1], $answer[2] ?? []);
    }
}
