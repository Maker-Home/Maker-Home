<?php

declare(strict_types=1);

namespace Plugins\SesEmail\Tests;

use App\Contracts\Capabilities\MailerFactory;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Integrations\MessageChannel;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Plugins\SesEmail\AmazonClients;
use Plugins\SesEmail\NoticeProof;
use Plugins\SesEmail\SesEmailTransport;
use Plugins\SesEmail\SigningCertificates;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The SES plugin against Amazon itself, in the sandbox group, which the default run leaves out: run on
 * purpose with `mh test sandbox`, with `MH_SANDBOX_SES_EMAIL` set to a JSON object of the plugin's
 * settings (`settings`) and the address its test sends to (`to`), best Amazon's mailbox simulator
 * (success@simulator.amazonses.com), which delivers nothing and touches no reputation. Skipped when it is
 * not set.
 */
#[Group('sandbox')]
final class SesEmailSandboxTest extends TestCase
{
    /**
     * Its own test passes with the sandbox's settings.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->transport()->selfTest();
        $this->assertInstanceOf(SelfTestOutcome::class, $outcome);

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * A message is taken by Amazon and answered with its id.
     */
    public function test_a_message_is_taken_by_amazon_and_answered_with_its_id(): void
    {
        $sent = $this->transport()->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Email, MessageRecipient::person($this->sandbox()['to']), 'A sandbox message', 'This message checks that the plugin sends through Amazon SES.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertNotSame('', $sent->externalId);
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     */
    private function transport(): SesEmailTransport
    {
        return new SesEmailTransport(
            new PluginContext('SesEmail', new PluginSettings($this->sandbox()['settings']), new MemoryPluginStore),
            new AmazonClients($this->app->make(MailerFactory::class)),
            new NoticeProof($this->app->make(SigningCertificates::class), new MemoryLogger),
            new RecordingDeliveryReports,
            $this->app->make(ClockInterface::class),
            new MemoryLogger,
        );
    }

    /**
     * The sandbox's settings and the address its test sends to; the test is skipped when none is given.
     *
     * @return array{settings: array<string, string>, to: string}
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.SesEmail');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null) || ! is_string($sandbox['to'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_SES_EMAIL is not set to the sandbox\'s settings and address.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $settings[$key] = $value;
            }
        }

        return ['settings' => $settings, 'to' => $sandbox['to']];
    }
}
