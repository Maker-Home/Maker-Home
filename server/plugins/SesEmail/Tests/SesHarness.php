<?php

declare(strict_types=1);

namespace Plugins\SesEmail\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Services\Integrations\LaravelMailerFactory;
use App\Support\Integrations\MemoryPluginCache;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Mail\MailManager;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Plugins\SesEmail\AmazonClients;
use Plugins\SesEmail\NoticeProof;
use Plugins\SesEmail\SesEmailTransport;
use Plugins\SesEmail\SigningCertificates;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\MemoryLogger;

/**
 * The SES plugin as a test drives it: made as the registry makes it, with complete settings unless a
 * test changes them, its store in memory, Amazon recorded at the kit's HTTP handler, the signing
 * certificate served by the faked checked call out, and the core's taker of reports in memory. Laravel's mailer
 * is built by Laravel's own mail manager.
 */
final class SesHarness
{
    /** The key id, which a test looks for where it must not be. */
    public const string KEY_ID = 'AKIAIOSFODNN7EXAMPLE';

    /** The secret access key, which a test looks for where it must not be. */
    public const string SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

    /** The application, booted once for the run. */
    private static ?Application $application = null;

    /** Amazon, recorded. */
    public readonly RecordedAmazon $amazon;

    /** The signing key and its served certificate. */
    public readonly SigningKey $key;

    /** The core's taker of reports. */
    public readonly RecordingDeliveryReports $reports;

    /** The checks of a call to an address from a setting. */
    public readonly FakeOutboundHttp $outbound;

    /** The plugin's own store. */
    public readonly MemoryPluginStore $store;

    /** The log. */
    public readonly MemoryLogger $log;

    /** The plugin's own memory, which lasts the test. */
    public readonly MemoryPluginCache $cache;

    /**
     * Everything the plugin is given, fresh.
     *
     * @param  ?SigningKey  $key  The signing key to serve; a new one when null.
     */
    public function __construct(?SigningKey $key = null)
    {
        $this->amazon = new RecordedAmazon;
        $this->key = $key ?? new SigningKey;
        $this->reports = new RecordingDeliveryReports;
        $this->outbound = $this->key->outbound;
        $this->store = new MemoryPluginStore;
        $this->log = new MemoryLogger;
        $this->cache = new MemoryPluginCache;
    }

    /**
     * Complete settings, as an admin saves them.
     *
     * @return array<string, string>
     */
    public static function settings(): array
    {
        return [
            'region' => 'us-east-1',
            'accessKeyId' => self::KEY_ID,
            'secretAccessKey' => self::SECRET,
            'fromAddress' => 'Notices <notices@example.org>',
            'configurationSet' => 'member-notices',
            'topicArn' => SigningKey::TOPIC,
            'signingCertificateAddress' => SigningKey::ADDRESS,
        ];
    }

    /**
     * The plugin, with the settings changed as given: a null value is a setting left unset.
     *
     * @param  array<string, ?string>  $changes  The settings to change.
     * @param  \DateTimeImmutable  $now  The time its clock shows.
     */
    public function transport(array $changes = [], \DateTimeImmutable $now = new \DateTimeImmutable('@1800000000')): SesEmailTransport
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (?string $value): bool => $value !== null);

        return new SesEmailTransport(
            new PluginContext('SesEmail', new PluginSettings($settings), $this->store, $this->cache),
            new AmazonClients(new LaravelMailerFactory(self::mailManager()), $this->amazon->handler()),
            new NoticeProof(new SigningCertificates($this->outbound), $this->log),
            $this->reports,
            new StoppedClock($now),
            $this->log,
        );
    }

    /**
     * Laravel's mail manager over an application of its own that holds only what a mailer is built
     * from: an empty configuration, the event dispatcher and a view factory. The global container is put
     * back as it was, so nothing else in the run sees this application.
     */
    private static function mailManager(): MailManager
    {
        if (self::$application === null) {
            $previous = Container::getInstance();
            $application = new Application(dirname(__DIR__, 3));
            Container::setInstance($previous);
            $events = new Dispatcher($application);
            $application->instance('config', new Repository(['services' => [], 'mail' => ['mailers' => []]]));
            $application->instance('events', $events);
            $application->instance('view', new Factory(new EngineResolver, new FileViewFinder(new Filesystem, []), $events));
            self::$application = $application;
        }

        return new MailManager(self::$application);
    }
}
