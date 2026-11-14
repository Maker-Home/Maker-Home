<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Integrations\MessageChannel;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginRegistry;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * Every plugin call that answers leaves a log line (docs/design.md LOG-1, INT-11): which plugin,
 * what for, the outcome, how long it took and the outside system's own id for what it carried. A fault is
 * logged where it is recorded.
 */
final class PluginCallLogTest extends IntegrationsTestCase
{
    public function test_a_call_that_answers_leaves_one_line_and_making_the_plugin_and_a_fault_none(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(PluginGuard::class);
        $this->app->forgetInstance(PluginRegistry::class);
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($plugin);
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);

        $sent = $this->send($transport);
        $this->script->misbehave($plugin->name(), 'send', 'writeThenThrow');
        $faulted = $this->send($transport);

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertInstanceOf(Refusal::class, $faulted);
        $lines = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['message'] === 'Plugin called'));
        $this->assertCount(1, $lines, 'Making the plugin is not a call out, and a fault is logged as a fault.');
        $this->assertTrue($log->has('error', 'Plugin fault'));
        $this->assertSame(['info', $plugin->name(), 'messageTransportInterface.send', 'answered', $sent->outsideMessageId], [$lines[0]['level'], $lines[0]['context']['plugin'], $lines[0]['context']['action'], $lines[0]['context']['outcome'], $lines[0]['context']['reference']]);
        $this->assertIsInt($lines[0]['context']['durationMs']);
    }

    /**
     * Send a message through a transport, as the core would.
     *
     * @param  MessageTransportInterface  $transport  The transport.
     */
    private function send(MessageTransportInterface $transport): SentMessage|Refusal
    {
        $message = new OutgoingMessage('key-'.$this->ids->next()->value, MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'Subject', 'Text');

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): SentMessage|Refusal => DB::transaction(static fn (): SentMessage|Refusal => $transport->send($message)));
    }
}
