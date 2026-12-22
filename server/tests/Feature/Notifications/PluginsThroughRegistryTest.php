<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\MailerFactory;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\NamedLock;
use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Enums\Notifications\Channel;
use App\Models\People\Person;
use App\Services\Hooks\CheckedOutboundHttp;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginClaims;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\MessageDelivery;
use App\Support\Hooks\OutboundHttpSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Plugins\SesEmail\AmazonClients;
use Plugins\SesEmail\SigningCertificates;
use Plugins\SesEmail\Tests\RecordedAmazon;
use Plugins\SesEmail\Tests\SigningKey;
use Plugins\Slack\SlackApi;
use Plugins\Slack\Tests\RecordedSlack;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\FixedHostResolver;
use Tests\Support\Hooks\TlsListener;
use Tests\Support\Notifications\ChosenPreferences;

/**
 * The email and chat plugins as the core is handed them (docs/design.md MSG-6, MSG-8, SEC-65, R101,
 * R104): found in `server/plugins`, made and guarded by the real registry, with their real stores and
 * settings, sending through the real send path with no transaction open. The chat plugin calls a
 * listener of the test's own through the real HTTP client; the email plugin reaches Amazon recorded at
 * its kit's HTTP handler and Laravel's real mailer, and proves a notice by fetching its certificate
 * through the real checked call out from a listener of the test's own, keeping it in the plugin's
 * memory in the real cache store. What a message was handed over as is kept on the message's record and
 * nowhere else, and one message is handed over once.
 */
final class PluginsThroughRegistryTest extends NotificationsTestCase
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
        // The checked call is proven against the test's own listener on the loopback, never past it, so
        // the base's refusal of a request no test faked is lifted here alone.
        $this->app->make(Factory::class)->allowStrayRequests();
        $this->swap(PluginFolders::class, new PluginFolders([base_path('plugins'), base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->preferences = new ChosenPreferences;
        $this->swap(NotificationPreferences::class, $this->preferences);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->listeners as $listener) {
            $listener->stop();
        }
        parent::tearDown();
    }

    public function test_a_chat_message_is_posted_through_the_real_client_recorded_on_the_message_and_nothing_kept_by_the_plugin(): void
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
        $this->assertSame('D0123ABCDE:1800000000.000100', $this->messagesOf($person)[0]->external_message_ref, 'The outside system\'s id is on the message\'s record.');
        $this->assertCount(1, $listener->requests(), 'The message was posted once.');
        $this->assertSame('POST /api/chat.postMessage HTTP/1.1', $listener->requests()[0]['line']);
        $this->assertSame(0, DB::table('plugin_faults')->where('plugin_id', $slack->recordId)->count());
        $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $slack->recordId)->count(), 'The plugin keeps no answer of its own.');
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
        $this->assertTrue($this->app->make(NamedLock::class)->acquireForTransaction(MessageDelivery::LOCK.$message->public_id, 0, $otherRun));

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
        $registry = $this->app->make(PluginRegistry::class);
        $transport = $registry->messageTransport($slack);
        $this->assertNotInstanceOf(Refusal::class, $transport);

        $found = $transport->findAccountByEmail('member@example.org');

        $this->assertSame('U0123ABCDE', $found);
        $this->assertSame('POST /api/users.lookupByEmail HTTP/1.1', $listener->requests()[0]['line'] ?? null);
        $tiny = $this->enablePlugin('TinyEcho', []);
        $echo = $registry->messageTransport($tiny);
        $this->assertNotInstanceOf(Refusal::class, $echo);
        $this->expectException(\LogicException::class);
        $echo->findAccountByEmail('member@example.org');
    }

    public function test_an_email_is_sent_through_laravel_s_mailer_and_its_bounce_lists_the_address_it_was_sent_to(): void
    {
        $amazon = new RecordedAmazon;
        $key = new SigningKey;
        $this->swap(OutboundHttp::class, $key->outbound);
        $this->app->bind(AmazonClients::class, fn (): AmazonClients => new AmazonClients($this->app->make(MailerFactory::class), $amazon->handler()));
        $ses = $this->enablePlugin('SesEmail', [
            'region' => 'us-east-1',
            'accessKeyId' => 'AKIAIOSFODNN7EXAMPLE',
            'secretAccessKey' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'fromAddress' => 'Notices <notices@example.org>',
            'topicArn' => SigningKey::TOPIC,
            'signingCertUrl' => SigningKey::URL,
        ]);
        $person = $this->people->person();
        $entry = $this->declareNotification();
        $this->preferences->channels[$entry->key] = [Channel::Email];

        $this->notify($entry, $person, $this->ids->next()->value);

        $message = $this->messagesOf($person)[0];
        $this->assertSame([['email', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $amazon->sends());
        $sesId = (string) $message->external_message_ref;
        $this->assertStringStartsWith('0100018f', $sesId, 'SES\'s id is on the message\'s record.');
        $this->assertSame(0, DB::table('plugin_store_entries')->where('plugin_id', $ses->recordId)->count());

        $at = CarbonImmutable::now()->toDateTimeImmutable();
        $bounce = SigningKey::bounce($sesId, ['forwarded-to@elsewhere.example.org'], 'Permanent', $at);
        $bounce['mail']['destination'] = [$this->emailOf($person)];
        $receiver = $this->app->make(PluginRegistry::class)->webhookReceiver($ses);
        $this->assertNotInstanceOf(Refusal::class, $receiver);
        $processed = $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), static fn (): mixed => $receiver->handle(new IncomingWebhook($key->notification('notice-1', $bounce, $at), 'text/plain', [], $at)));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([['email', 'bounced']], $this->channelStates($person));
        $listed = DB::table('suppressed_addresses')->pluck('address')->all();
        $this->assertContains($this->emailOf($person), $listed, 'The address the message was sent to is listed.');
        $this->assertNotContains('forwarded-to@elsewhere.example.org', $listed, 'The address it was forwarded to is not.');
    }

    public function test_a_notice_is_proven_through_the_registry_and_the_real_checked_call_and_one_fetch_serves_two_door_calls(): void
    {
        $key = new SigningKey;
        $host = (string) parse_url(SigningKey::URL, PHP_URL_HOST);
        $amazonsCertificate = TlsListener::issue($host);
        $listener = TlsListener::start($amazonsCertificate, 'body', $key->certificate);
        $this->listeners[] = $listener;
        $this->settings->set(OutboundHttpSettings::PRIVATE_HOSTS, [$host]);
        $this->swap(OutboundHttp::class, new CheckedOutboundHttp($this->app->make(Factory::class), new FixedHostResolver([$host => ['127.0.0.1']]), $this->settings, $amazonsCertificate['authority']));
        $this->app->bind(SigningCertificates::class, fn (): SigningCertificates => new SigningCertificates($this->app->make(OutboundHttp::class), $listener->port));
        /** @var CacheRepository $store The cache store in the database, as production keeps a plugin's memory. */
        $store = $this->app->make('cache')->store('database');
        $this->swap(CacheRepository::class, $store);
        $this->app->forgetInstance(PluginRegistry::class);
        $ses = $this->enablePlugin('SesEmail', [
            'region' => 'us-east-1',
            'accessKeyId' => 'AKIAIOSFODNN7EXAMPLE',
            'secretAccessKey' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'fromAddress' => 'Notices <notices@example.org>',
            'topicArn' => SigningKey::TOPIC,
            'signingCertUrl' => SigningKey::URL,
        ]);
        $at = CarbonImmutable::now()->toDateTimeImmutable();
        $prove = function (string $noticeId) use ($ses, $key, $at): mixed {
            $receiver = $this->app->make(PluginRegistry::class)->webhookReceiver($ses);
            $this->assertNotInstanceOf(Refusal::class, $receiver);

            return $receiver->verify(new IncomingWebhook($key->notification($noticeId, SigningKey::bounce('ses-'.$noticeId, ['gone@example.org'], 'Permanent', $at), $at), 'text/plain', [], $at));
        };

        DB::beginTransaction();
        $first = $prove('notice-r1');
        DB::rollBack();
        DB::beginTransaction();
        $second = $prove('notice-r2');
        DB::commit();

        foreach ([$first, $second] as $proof) {
            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        }
        $requests = $listener->requests();
        $this->assertCount(1, $requests, 'The certificate fetched in a call that rolled back is kept for the next call.');
        $this->assertSame('GET '.parse_url(SigningKey::URL, PHP_URL_PATH).' HTTP/1.1', $requests[0]['line']);
    }

    public function test_two_proofs_inside_open_transactions_make_one_fetch_of_the_certificate(): void
    {
        $key = new SigningKey;
        $host = (string) parse_url(SigningKey::URL, PHP_URL_HOST);
        $amazonsCertificate = TlsListener::issue($host);
        $listener = TlsListener::start($amazonsCertificate, 'body', $key->certificate);
        $this->listeners[] = $listener;
        $this->settings->set(OutboundHttpSettings::PRIVATE_HOSTS, [$host]);
        $this->swap(OutboundHttp::class, new CheckedOutboundHttp($this->app->make(Factory::class), new FixedHostResolver([$host => ['127.0.0.1']]), $this->settings, $amazonsCertificate['authority']));
        $this->app->bind(SigningCertificates::class, fn (): SigningCertificates => new SigningCertificates($this->app->make(OutboundHttp::class), $listener->port));
        /** @var CacheRepository $store The cache store in the database, as production keeps a plugin's memory. */
        $store = $this->app->make('cache')->store('database');
        // The plugin's record is shared by the run's tests: a certificate an earlier one fetched is forgotten.
        $store->flush();
        $this->swap(CacheRepository::class, $store);
        config(['database.connections.claimsOfTheTest' => config('database.connections.'.config('database.default'))]);
        $this->swap(PluginClaims::class, PluginClaims::onConnectionOfTheirOwn(DB::connection('claimsOfTheTest'), 'test-'.bin2hex(random_bytes(4)).'-'));
        $this->app->forgetInstance(PluginRegistry::class);
        $ses = $this->enablePlugin('SesEmail', [
            'region' => 'us-east-1',
            'accessKeyId' => 'AKIAIOSFODNN7EXAMPLE',
            'secretAccessKey' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'fromAddress' => 'Notices <notices@example.org>',
            'topicArn' => SigningKey::TOPIC,
            'signingCertUrl' => SigningKey::URL,
        ]);
        $at = CarbonImmutable::now()->toDateTimeImmutable();
        $prove = function (string $noticeId) use ($ses, $key, $at): mixed {
            // Each proof is another request's: a registry, a plugin and its memory of its own.
            $this->app->forgetInstance(PluginRegistry::class);
            $receiver = $this->app->make(PluginRegistry::class)->webhookReceiver($ses);
            $this->assertNotInstanceOf(Refusal::class, $receiver);

            return $receiver->verify(new IncomingWebhook($key->notification($noticeId, SigningKey::bounce('ses-'.$noticeId, ['gone@example.org'], 'Permanent', $at), $at), 'text/plain', [], $at));
        };

        DB::beginTransaction();
        $first = $prove('notice-t1');
        DB::beginTransaction();
        $second = $prove('notice-t2');
        DB::commit();
        DB::commit();
        $later = $prove('notice-t3');

        $this->assertInstanceOf(WebhookVerification::class, $first);
        $this->assertSame(WebhookVerificationStatus::Verified, $first->status);
        $this->assertInstanceOf(Refusal::class, $second, 'While the fetch it would make is claimed, a notice cannot be proven now, and Amazon sends it again.');
        $this->assertSame(RefusalCode::Unavailable, $second->code);
        $this->assertInstanceOf(WebhookVerification::class, $later);
        $this->assertSame(WebhookVerificationStatus::Verified, $later->status);
        $this->assertCount(1, $listener->requests(), 'One fetch for the three notices.');
    }

    /**
     * Put the chat plugin in use with its settings, its Web API at a listener of the test's own.
     *
     * @param  int  $port  The listener's port.
     */
    private function slack(int $port): InstalledPlugin
    {
        $this->bindSlackApi($port);

        return $this->enablePlugin('Slack', ['botToken' => RecordedSlack::TOKEN, 'signingSecret' => '8f742231b10e8888abcd99edabcd85a5']);
    }

    /**
     * Have the container give the chat plugin its Web API at a port of the loopback address, the test's
     * authority trusted.
     *
     * @param  int  $port  The port.
     */
    private function bindSlackApi(int $port): void
    {
        $this->app->bind(SlackApi::class, static fn (): SlackApi => new SlackApi(new Factory, 'https://localhost:'.$port.'/api/', self::$certificate['authority']));
    }

    /**
     * Give a plugin of `server/plugins` its settings and put it in use, as an admin would.
     *
     * @param  string  $name  Its name.
     * @param  array<string, string>  $settings  Its settings.
     */
    private function enablePlugin(string $name, array $settings): InstalledPlugin
    {
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(function () use ($administration, $name, $settings): mixed {
            $changed = $administration->changeSettings($this->plugin($name), $settings);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $administration->changeState($changed, PluginState::InUse);
        }));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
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
            $this->app->make(Notifier::class)->send($entry->key, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, 'link' => 'https://example.org/x']), $origin);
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
