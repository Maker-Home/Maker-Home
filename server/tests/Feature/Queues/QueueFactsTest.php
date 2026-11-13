<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\Guardianships;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Integrations\ProviderFaultKind;
use App\Enums\Notifications\TiedBy;
use App\Enums\People\NotWorkingReason;
use App\Enums\System\LogLevel;
use App\Http\Requests\IntegrationKeys\ListIntegrationKeysRequest;
use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Models\People\ContactPoint;
use App\Services\Integrations\ProviderFaults;
use App\Services\Notifications\DoNotSendList;
use App\Services\Queues\Facts\SystemFaults;
use App\Services\System\StoredLog;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\System\LogLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;

/**
 * The queues this phase has facts for (docs/design.md QUE-3, LOG-5, INT-14, NTF-6, AGE-8, R40), each read
 * from what its part already records: an item comes when its fact holds and goes when it stops, and a
 * logged error or a provider fault, which has no fact that changes, leaves the system faults queue by
 * age. A take ends with its item: when the same record comes back, it comes back untaken.
 */
final class QueueFactsTest extends QueuesTestCase
{
    public function test_a_logged_error_and_a_provider_fault_leave_system_faults_by_age(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::SystemFaults, [$worker['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $message = 'A sample failure '.$this->ids->next()->value;
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Error, $message, null, null, []));
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Warning, $message.' warned', null, null, []));
        $logged = $this->app->make(SystemFaults::class)->logEntryId((int) DB::table('log_entries')->where('message', $message)->value('id'));
        $warned = $this->app->make(SystemFaults::class)->logEntryId((int) DB::table('log_entries')->where('message', $message.' warned')->value('id'));
        $transport = $this->transport();
        $summary = 'Sample fault '.$this->ids->next()->value;
        $this->app->make(ProviderFaults::class)->record($transport, 'send', ProviderFaultKind::TimedOut, $summary);
        $fault = (string) DB::table('provider_faults')->where('summary', 'send: '.$summary)->value('public_id');

        $now = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);
        $this->travel(71)->hours();
        $this->callers->proveSecondFactor($worker['session']);
        $later = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);
        $this->travel(2)->hours();
        $this->callers->proveSecondFactor($worker['session']);
        $gone = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);

        $this->assertSame(['kind' => 'logEntry', 'id' => $logged->value], $now[$logged->value]['record'] ?? null);
        $this->assertArrayNotHasKey($warned->value, $now, 'Only an error is a fault.');
        $this->assertSame(['kind' => 'providerFault', 'id' => $fault], $now[$fault]['record'] ?? null);
        $this->assertArrayHasKey($logged->value, $later);
        $this->assertArrayHasKey($fault, $later);
        $this->assertArrayNotHasKey($logged->value, $gone, 'Gone after the hours the setting gives.');
        $this->assertArrayNotHasKey($fault, $gone);
        $this->assertSame($logged->value, $this->app->make(SystemFaults::class)->logEntryId((int) DB::table('log_entries')->where('message', $message)->value('id'))->value, 'A line keeps its id.');
    }

    public function test_a_provider_fault_shows_once_as_the_fault_and_not_again_as_the_error_it_logged(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::SystemFaults, [$worker['role']], $manager['headers']);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(ProviderFaults::class);
        $summary = 'Sample fault '.$this->ids->next()->value;

        $this->app->make(ProviderFaults::class)->record($this->transport(), 'send', ProviderFaultKind::Threw, $summary);
        $fault = (string) DB::table('provider_faults')->where('summary', 'send: '.$summary)->value('public_id');
        $line = $log->entries()[count($log->entries()) - 1] ?? null;
        $this->assertNotNull($line);
        $this->assertSame($fault, $line['context'][ProviderFaults::LOGGED_FAULT_ID] ?? null, 'The error line names its fault.');
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Error, $line['message'], null, null, $line['context']));
        $stored = $this->app->make(SystemFaults::class)->logEntryId((int) DB::table('log_entries')->where('context', 'like', '%'.$fault.'%')->value('id'));

        $items = $this->itemsOf(QueueKey::SystemFaults, $worker['headers']);
        $this->assertArrayHasKey($fault, $items);
        $this->assertArrayNotHasKey($stored->value, $items);
    }

    public function test_a_person_whose_email_is_refused_and_who_has_no_other_channel_is_unreachable_until_a_chat_account_works(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::Unreachable, [$worker['role']], $manager['headers']);
        $person = $this->people->person();
        $reachable = $this->people->person();
        $email = (string) (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_messages', true)->where('kind', 'email')->value('value');
        $chat = $this->transport(['carriesChat']);

        $before = $this->itemsOf(QueueKey::Unreachable, $worker['headers']);
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($email, NotWorkingReason::Bounced, null)));
        $listed = $this->itemsOf(QueueKey::Unreachable, $worker['headers']);
        DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->tie($person, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), TiedBy::Hand));
        $tied = $this->itemsOf(QueueKey::Unreachable, $worker['headers']);

        $this->assertArrayNotHasKey($person->public_id, $before);
        $this->assertSame(['kind' => 'person', 'id' => $person->public_id], $listed[$person->public_id]['record'] ?? null);
        $this->assertArrayNotHasKey($reachable->public_id, $listed);
        $this->assertArrayNotHasKey($person->public_id, $tied, 'A chat account that works reaches them.');
    }

    public function test_a_young_person_leaves_guardian_missing_on_turning_18(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian(17);

        $this->assertArrayHasKey($minor->public_id, $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']));
        $this->travel(366)->days();
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::GuardianMissing)?->reader();
        $this->assertNotNull($reader);
        $this->assertNotContains($minor->public_id, array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $reader->items()), 'Signed-in tokens end within the year, so the reader is asked directly.');
    }

    public function test_a_young_person_whose_guardian_is_added_and_then_removed_comes_back_untaken(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $minor = $this->minorWithoutGuardian(15);
        $this->travel(1)->minutes();
        $this->callOperation('PUT', '/api/v1/queues/guardianMissing/items/'.$minor->public_id.'/taker', headers: $worker['headers'])->assertStatus(200);

        $this->travel(1)->minutes();
        $guardian = $this->addGuardian($minor);
        $left = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']);
        $this->travel(1)->minutes();
        $this->assertTrue($this->app->make(Guardianships::class)->remove($guardian, $minor));
        $back = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers']);

        $this->assertArrayNotHasKey($minor->public_id, $left);
        $this->assertArrayHasKey($minor->public_id, $back);
        $this->assertNull($back[$minor->public_id]['takenBy'], 'The take ended when the item left.');
    }

    public function test_a_quiet_key_is_an_item_until_it_calls_and_comes_back_untaken_when_it_goes_quiet_again(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveQueue(QueueKey::GoneQuiet, [$worker['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'permissions' => ['system.integrationKey.view'], 'expectedEverySeconds' => 600], $manager['headers']);
        $made->assertStatus(201);
        $keyId = (string) $made->json('integrationKey.id');
        $key = ['MH-Integration-Key' => (string) $made->json('key')];
        $taker = '/api/v1/queues/goneQuiet/items/'.$keyId.'/taker';

        $this->travel(9)->minutes();
        $this->assertArrayNotHasKey($keyId, $this->itemsOf(QueueKey::GoneQuiet, $worker['headers']), 'Not quiet within its time.');
        $this->travel(3)->minutes();
        $quiet = $this->itemsOf(QueueKey::GoneQuiet, $worker['headers']);
        $this->callOperation('PUT', $taker, headers: $worker['headers'])->assertStatus(200);
        $this->travel(1)->minutes();
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $key)->assertStatus(200);
        $heard = $this->itemsOf(QueueKey::GoneQuiet, $worker['headers']);
        $this->callOperation('PUT', $taker, headers: $worker['headers'])->assertStatus(404);
        $this->travel(12)->minutes();
        $again = $this->itemsOf(QueueKey::GoneQuiet, $worker['headers']);

        $this->assertSame(['kind' => 'integrationKey', 'id' => $keyId], $quiet[$keyId]['record'] ?? null);
        $this->assertArrayNotHasKey($keyId, $heard, 'It left when it called.');
        $this->assertArrayHasKey($keyId, $again);
        $this->assertNull($again[$keyId]['takenBy'], 'The take ended when the item left.');
    }

    /**
     * Call an operation, as the base class does, and forget the integration keys' form requests too.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([ListIntegrationKeysRequest::class, MakeIntegrationKeyRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }
}
