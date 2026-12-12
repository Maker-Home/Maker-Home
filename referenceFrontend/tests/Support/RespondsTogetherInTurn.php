<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\PendingCall;
use Illuminate\Http\Client\Response;

/**
 * A test transport's round of reads sent together (App\ApiClient\ApiTransport::sendTogether()): each call
 * is answered through the transport's own `send()`, in the order added, and the round is recorded by its
 * operations' ids, so a test names what a page sent together.
 */
trait RespondsTogetherInTurn
{
    /** @var list<list<string>> Each round sent together, as its calls' operation ids in the order added. */
    public array $sentTogether = [];

    /**
     * Answer each call of the round through `send()`, in the order added, and record the round.
     *
     * @param  array<array-key, PendingCall<mixed>>  $calls  The reads, each under its own key.
     * @return array<array-key, Response> Every key's answer.
     */
    #[\Override]
    public function sendTogether(array $calls): array
    {
        $this->sentTogether[] = array_values(array_map(static fn (PendingCall $call): string => $call->operationId, $calls));
        $responses = [];
        foreach ($calls as $key => $call) {
            $responses[$key] = $this->send('GET', $call->path, $call->query, null, $call->headers);
        }

        return $responses;
    }
}
