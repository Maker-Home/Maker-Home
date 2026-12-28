<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\MessageChannel;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginRegistry;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * Every plugin call that answers leaves a log line: which plugin, what for, the outcome, how long it took and the
 * outside system's own id for what it carried; a fault leaves one error line with its summary and its detail (LOG-1,
 * INT-11, LOG-3).
 */
final class PluginCallLogTest extends IntegrationsTestCase
{
    public function test_a_call_that_answers_leaves_one_line_and_making_the_plugin_and_a_fault_none(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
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
        $this->assertSame(['info', $plugin->name(), 'messageTransportInterface.send', 'answered', $sent->externalId], [$lines[0]['level'], $lines[0]['context']['plugin'], $lines[0]['context']['action'], $lines[0]['context']['outcome'], $lines[0]['context']['reference']]);
        $this->assertIsInt($lines[0]['context']['durationMs']);
    }

    public function test_the_line_of_a_fault_carries_its_summary_and_the_same_detail_as_the_listed_fault(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->app->forgetInstance(PluginGuard::class);
        $this->app->forgetInstance(PluginRegistry::class);
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($plugin);
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);
        $this->script->misbehave($plugin->name(), 'send', 'connectionLost');

        $this->assertInstanceOf(Refusal::class, $this->send($transport));

        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView]);
        $this->permissions->authorize($adminId, $plugin->id);
        $listed = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value.'/faults', headers: $as)->assertStatus(200)->json('items.0');
        $lines = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['message'] === 'Plugin fault'));
        $this->assertCount(1, $lines);
        $this->assertSame(['error', 'Its call out could not connect or timed out.', $listed['detail']], [$lines[0]['level'], $lines[0]['context']['summary'], $lines[0]['context']['detail']]);
        $this->assertStringStartsWith('Illuminate\Http\Client\ConnectionException: ', (string) $listed['detail']);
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
