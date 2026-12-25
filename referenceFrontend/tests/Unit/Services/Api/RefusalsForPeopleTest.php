<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Api;

use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use PHPUnit\Framework\TestCase;
use Tests\Support\MemoryLogger;

/**
 * The developer's message of a refusal goes to the log and the page gets the rest.
 */
final class RefusalsForPeopleTest extends TestCase
{
    public function test_the_developers_message_goes_to_the_log_and_the_page_gets_the_rest(): void
    {
        $log = new MemoryLogger;
        $refusal = Refusal::fromArray(['error' => ['code' => 'overLimit', 'message' => 'Too many tries. Wait a minute.', 'devMessage' => 'The signIn class allows 5 a minute.', 'fields' => []]]);

        $shown = (new RefusalsForPeople($log))->forPerson($refusal, 'listPeople');

        $this->assertSame('overLimit', $shown->code);
        $this->assertSame('Too many tries. Wait a minute.', $shown->message);
        $this->assertSame([[
            'level' => 'info',
            'message' => 'The API refused a call',
            'context' => ['operation' => 'listPeople', 'code' => 'overLimit', 'devMessage' => 'The signIn class allows 5 a minute.'],
        ]], $log->entries());
    }
}
