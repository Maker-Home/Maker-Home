<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\Mailers;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\NamedLock;
use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\Notifications\Notifier;
use App\Enums\Integrations\ProviderState;
use App\Enums\Notifications\Channel;
use App\Models\People\Person;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Notifications\MessageDelivery;
use App\Support\Integrations\InstalledProvider;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Providers\SesEmail\AmazonClients;
use Providers\SesEmail\Tests\RecordedAmazon;
use Providers\SesEmail\Tests\SigningKey;
use Providers\Slack\SlackApi;
use Providers\Slack\Tests\RecordedSlack;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\TlsListener;
use Tests\Support\Notifications\ChosenPreferences;

/**
 * The email and chat providers as the core is handed them (docs/design.md MSG-6, MSG-8, SEC-65, R101,
 * R104): found in `server/providers`, made and guarded by the real registry, with their real stores and
 * settings, sending through the real send path with no transaction open. The chat provider calls a
 * listener of the test's own through the real HTTP client; the email provider reaches Amazon recorded at
 * its kit's HTTP handler and Laravel's real mailer. What a message was handed over as is kept on the
 * message's record and nowhere else, and one message is handed over once.
 */
final class ProvidersThroughRegistryTest extends NotificationsTestCase
{
    /** @var array{authority: string, authorityKey: string, cert: string, key: string} */
    private static array $certificate;

    /** @var list<TlsListener> */
    private array $listeners = [];

    private ChosenPreferences $preferences;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$certificate = TlsListener::issue('localhost');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ProviderFolders::class, new ProviderFolders([base_path('providers'), base_path('tests/Support/Integrations/Providers')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(ProviderRegistry::class);
        $this->preferences = new ChosenPreferences;
        $this->app->instance(NotificationPreferences::class, $this->preferences);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->listeners as $listener) {
            $listener->stop();
        }
        parent::tearDown();
    }

    public function test_a_chat_message_is_posted_through_the_real_client_recorded_on_the_message_and_nothing_kept_by_the_provider(): void
    {
        $listener = $this->listenWith('{"ok":true,"channel":"D0123ABCDE","ts":"1800000000.000100"}');
        $slack = $this->slack($listener->port);
        $person = $this->people->person();
        $this->tieChat($person, $slack);
        $entry = $this->chatNotification();
        $origin = $this->ids->next()->value;

        $this->notify($entry, $person, $origin);
        $this->notify($entry, $person, $origin);

        $this->assertSame([['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertSame('D0123ABCDE:1800000000.000100', $this->messagesOf($person)[0]->provider_message_ref, 'The outside system\'s id is on the message\'s record.');
        $this->assertCount(1, $listener->requests(), 'The message was posted once.');
        $this->assertSame('POST /api/chat.postMessage HTTP/1.1', $listener->requests()[0]['line']);
        $this->assertSame(0, DB::table('provider_faults')->where('provider_id', $slack->recordId)->count());
        $this->assertSame(0, DB::table('provider_store_entries')->where('provider_id', $slack->recordId)->count(), 'The provider keeps no answer of its own.');
    }

    public function test_a_message_another_run_is_handing_over_waits_and_is_then_sent_once(): void
    {
        $slack = $this->slack(TlsListener::closedPort());
        $person = $this->people->person();
        $this->tieChat($person, $slack);
        $entry = $this->chatNotification();
        $origin = $this->ids->next()->value;
        $this->notifyExpectingWait($entry, $person, $origin);
        $message = $this->messagesOf($person)[0];
        $listener = $this->listenWith('{"ok":true,"channel":"D0123ABCDE","ts":"1800000000.000200"}');
        $this->bindSlackApi($listener->port);
        config(['database.connections.otherRun' => config('database.connections.'.config('database.default'))]);
        $otherRun = DB::connection('otherRun');
        $otherRun->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction(MessageDelivery::LOCK.$message->public_id, 0, $otherRun));

        $this->notifyExpectingWait($entry, $person, $origin);
        $this->assertSame([], $listener->requests(), 'A run that finds the message being handed over hands over nothing.');
        $otherRun->rollBack();
        $this->notify($entry, $person, $origin);

        $this->assertSame([['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $listener->requests());
    }

    public function test_an_account_is_found_by_email_through_the_guard_only_of_a_transport_that_declares_it(): void
    {
        $listener = $this->listenWith('{"ok":true,"user":{"id":"U0123ABCDE","deleted":false,"is_bot":false}}');
        $slack = $this->slack($listener->port);
        $registry = $this->app->make(ProviderRegistry::class);
        $transport = $registry->messageTransport($slack);
        $this->assertNotInstanceOf(Refusal::class, $transport);

        $found = $transport->accountFor('member@example.org');

        $this->assertSame('U0123ABCDE', $found);
        $this->assertSame('POST /api/users.lookupByEmail HTTP/1.1', $listener->requests()[0]['line'] ?? null);
        $tiny = $this->enableProvider('TinyEcho', []);
        $echo = $registry->messageTransport($tiny);
        $this->assertNotInstanceOf(Refusal::class, $echo);
        $this->expectException(\LogicException::class);
        $echo->accountFor('member@example.org');
    }

    public function test_an_email_is_sent_through_laravel_s_mailer_and_its_bounce_lists_the_address_it_was_sent_to(): void
    {
        $amazon = new RecordedAmazon;
        $key = new SigningKey;
        $this->app->instance(OutboundHttp::class, $key->outbound);
        $this->app->bind(AmazonClients::class, fn (): AmazonClients => new AmazonClients($this->app->make(Mailers::class), $amazon->handler()));
        $ses = $this->enableProvider('SesEmail', [
            'region' => 'us-east-1',
            'accessKeyId' => 'AKIAIOSFODNN7EXAMPLE',
            'secretAccessKey' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'fromAddress' => 'Notices <notices@example.org>',
            'topicArn' => SigningKey::TOPIC,
            'signingCertificateAddress' => SigningKey::ADDRESS,
        ]);
        $person = $this->people->person();
        $entry = $this->declareNotification();
        $this->preferences->channels[$entry->key] = [Channel::Email];

        $this->notify($entry, $person, $this->ids->next()->value);

        $message = $this->messagesOf($person)[0];
        $this->assertSame([['email', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $amazon->sends());
        $sesId = (string) $message->provider_message_ref;
        $this->assertStringStartsWith('0100018f', $sesId, 'SES\'s id is on the message\'s record.');
        $this->assertSame(0, DB::table('provider_store_entries')->where('provider_id', $ses->recordId)->count());

        $at = CarbonImmutable::now()->toDateTimeImmutable();
        $bounce = SigningKey::bounce($sesId, ['forwarded-to@elsewhere.example.org'], 'Permanent', $at);
        $bounce['mail']['destination'] = [$this->emailOf($person)];
        $receiver = $this->app->make(ProviderRegistry::class)->webhookReceiver($ses);
        $this->assertNotInstanceOf(Refusal::class, $receiver);
        $processed = $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), static fn (): mixed => $receiver->process(new IncomingCall($key->notification('notice-1', $bounce, $at), 'text/plain', [], $at)));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertSame([['email', 'bounced']], $this->channelStates($person));
        $listed = DB::table('do_not_send_addresses')->pluck('address')->all();
        $this->assertContains($this->emailOf($person), $listed, 'The address the message was sent to is listed.');
        $this->assertNotContains('forwarded-to@elsewhere.example.org', $listed, 'The address it was forwarded to is not.');
    }

    /**
     * Put the chat provider in use with its settings, its Web API at a listener of the test's own.
     *
     * @param  int  $port  The listener's port.
     */
    private function slack(int $port): InstalledProvider
    {
        $this->bindSlackApi($port);

        return $this->enableProvider('Slack', ['botToken' => RecordedSlack::TOKEN, 'signingSecret' => '8f742231b10e8888abcd99edabcd85a5', 'channels' => RecordedSlack::CHANNEL]);
    }

    /**
     * Have the container give the chat provider its Web API at a port of the loopback address, the test's
     * authority trusted.
     *
     * @param  int  $port  The port.
     */
    private function bindSlackApi(int $port): void
    {
        $this->app->bind(SlackApi::class, static fn (): SlackApi => new SlackApi(new Factory, 'https://localhost:'.$port.'/api/', self::$certificate['authority']));
    }

    /**
     * Give a provider of `server/providers` its settings and put it in use, as an admin would.
     *
     * @param  string  $name  Its name.
     * @param  array<string, string>  $settings  Its settings.
     */
    private function enableProvider(string $name, array $settings): InstalledProvider
    {
        $administration = $this->app->make(ProviderAdministration::class);
        $provider = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(function () use ($administration, $name, $settings): mixed {
            $changed = $administration->changeSettings($this->provider($name), $settings);
            $this->assertInstanceOf(InstalledProvider::class, $changed);

            return $administration->changeState($changed, ProviderState::InUse);
        }));
        $this->assertInstanceOf(InstalledProvider::class, $provider);

        return $provider;
    }

    /**
     * A notification of the test's own that goes by chat to a person.
     */
    private function chatNotification(): NotificationEntry
    {
        $entry = $this->declareNotification();
        $this->preferences->channels[$entry->key] = [Channel::ChatDirectMessage];

        return $entry;
    }

    /**
     * Send a notification to a person, in a worker as the system, with no transaction open.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Person  $person  The person.
     * @param  string  $origin  What caused it.
     */
    private function notify(NotificationEntry $entry, Person $person, string $origin): void
    {
        $this->asJob(function () use ($entry, $person, $origin): void {
            $this->assertSame(0, DB::transactionLevel());
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => $person->name, 'link' => 'https://example.org/x']), $origin);
        });
    }

    /**
     * Send it and expect the message to be left waiting for the job's next try.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Person  $person  The person.
     * @param  string  $origin  What caused it.
     */
    private function notifyExpectingWait(NotificationEntry $entry, Person $person, string $origin): void
    {
        try {
            $this->notify($entry, $person, $origin);
            $this->fail('The message is to wait for the job\'s next try.');
        } catch (MessageNotYetSent) {
        }
        $this->assertSame([['chatDirectMessage', 'waiting']], $this->channelStates($person));
    }

    /**
     * Start a listener the test stops, answering every call with a body.
     *
     * @param  string  $body  The body.
     */
    private function listenWith(string $body): TlsListener
    {
        $listener = TlsListener::start(self::$certificate, 'body', $body);
        $this->listeners[] = $listener;

        return $listener;
    }
}
