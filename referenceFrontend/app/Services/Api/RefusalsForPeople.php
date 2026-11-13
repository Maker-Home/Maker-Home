<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\ApiClient\Refusal;
use App\Support\Api\ShownRefusal;
use Psr\Log\LoggerInterface;

/**
 * Turns the API's refusal into what a page shows (docs/design.md API-3). The developer's message is
 * for whoever wrote the call, so it goes to the log, with the code, and never to a person. A refusal is
 * an expected answer, so it is logged at `info`.
 */
final readonly class RefusalsForPeople
{
    /**
     * @param  LoggerInterface  $log  Where the developer's message goes.
     */
    public function __construct(private LoggerInterface $log) {}

    /**
     * The refusal as a page may show it.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $operation  The operation that was called, for the log.
     */
    public function forPerson(Refusal $refusal, string $operation): ShownRefusal
    {
        $this->log->info('The API refused a call', [
            'operation' => $operation,
            'code' => $refusal->error->code,
            'devMessage' => $refusal->error->devMessage,
        ]);

        return ShownRefusal::of($refusal);
    }
}
