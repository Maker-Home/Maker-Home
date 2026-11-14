<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Integrations\MessageChannel;
use App\Services\Integrations\ProviderGuard;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * Every provider call that answers leaves a log line (docs/design.md LOG-1, INT-11): which provider,
 * what for, the outcome, how long it took and the provider's own id for what it carried. A fault is
 * logged where it is recorded.
 */
final class ProviderCallLogTest extends IntegrationsTestCase
{
    public function test_a_call_that_answers_leaves_one_line_and_making_the_provider_and_a_fault_none(): void
    {
        $provider = $this->enable($this->placeProvider());
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(ProviderGuard::class);
        $this->app->forgetInstance(ProviderRegistry::class);
        $transport = $this->app->make(ProviderRegistry::class)->messageTransport($provider);
        $this->assertInstanceOf(MessageTransport::class, $transport);

        $sent = $this->send($transport);
        $this->script->misbehave($provider->name(), 'send', 'writeThenThrow');
        $faulted = $this->send($transport);

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertInstanceOf(Refusal::class, $faulted);
        $lines = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['message'] === 'Provider called'));
        $this->assertCount(1, $lines, 'Making the provider is not a call out, and a fault is logged as a fault.');
        $this->assertTrue($log->has('error', 'Provider fault'));
        $this->assertSame(['info', $provider->name(), 'messageTransport.send', 'answered', $sent->providerMessageId], [$lines[0]['level'], $lines[0]['context']['provider'], $lines[0]['context']['action'], $lines[0]['context']['outcome'], $lines[0]['context']['reference']]);
        $this->assertIsInt($lines[0]['context']['durationMs']);
    }

    /**
     * Send a message through a transport, as the core would.
     *
     * @param  MessageTransport  $transport  The transport.
     */
    private function send(MessageTransport $transport): SentMessage|Refusal
    {
        $message = new OutgoingMessage('key-'.$this->ids->next()->value, MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'Subject', 'Text');

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): SentMessage|Refusal => DB::transaction(static fn (): SentMessage|Refusal => $transport->send($message)));
    }
}
