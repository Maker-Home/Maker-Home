<?php

declare(strict_types=1);

namespace Plugins\Twilio\Tests;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Integrations\MessageChannel;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Plugins\Twilio\TwilioApi;
use Plugins\Twilio\TwilioPlugin;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\RecordingTextReplies;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The Twilio plugin against a real account, in the sandbox group, which the default run leaves out: run
 * on purpose with `mh test sandbox`, with `MH_SANDBOX_TWILIO` set to a JSON object of the plugin's
 * settings (`settings`, `validitySeconds` among them as a number) for an account kept for testing, and a
 * number the tester holds (`phone`, in its full form). Twilio's test credentials cannot run it: they take
 * no Messaging Service and send no delivery states. Skipped when it is not set.
 *
 * This comment is the plugin's own list of what is still to confirm (docs/design.md R365): each point is
 * built to Twilio's documentation, its recorded answer says what the documentation says, and only a real
 * account can show it.
 *
 * 1. The carriers' registration, for an ordinary number (a toll-free one is verified in its place): the
 *    organization's legal name and tax number, a working website, a published privacy policy and terms
 *    that name texts, how people agree with the consent wording, and samples covering a notice, a broadcast
 *    and the confirmation code. Until it is approved a text to a United States number fails with 30034.
 * 2. The names of the restricted key's two permissions, and that such a key can read the service for the
 *    self test.
 * 3. A signing key of the account's own: that it signs the same string the account's token does, both
 *    algorithms, and the exact form of `X-Twilio-Webhooks-Signature-Settings`.
 * 4. That a delivery state carries `To`, and which states are posted when a service sends.
 * 5. That the empty TwiML document a message is answered with is taken quietly, sent as `text/xml`.
 * 6. Without Advanced Opt-Out: whether STOP and HELP reach the address, what Twilio replies, and that only
 *    a one-word message counts. With it: `OptOutType` for each of STOP, START and HELP.
 * 7. Whether 21610 comes at the call or as a state when a service sends; and which HTTP status comes
 *    with each refusal's code (400 is recorded).
 * 8. That creating a message takes no idempotency key, and what a repeat does.
 * 9. Real traffic to dead numbers: how often 30005 is a passing fault, and what a toll-free number's
 *    STOP at the carrier looks like.
 * 10. A 429's form, and whether it says how long to wait.
 * 11. The address behind the real proxy: its port, its ending, and that the fragment for retries is
 *     honoured and not signed.
 * 12. Changing the account's token or the signing key: what is lost between the change at Twilio and the
 *     change of the setting.
 * 13. The registered sender's rate, against the size of a broadcast and the setting `validitySeconds`.
 * 14. The real short wordings: their segments, and that the carriers' filters pass them.
 * 15. What a trial account refuses.
 * 16. That a subaccount's calls are signed with its own token.
 * 17. The form of an API key's id, which the plugin holds only to letters and digits.
 */
#[Group('sandbox')]
final class TwilioSandboxTest extends TestCase
{
    /**
     * Its own test passes with the sandbox's settings.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * A text to the tester's number is taken and answered with an id.
     */
    public function test_a_text_to_the_tester_s_number_is_taken_and_answered_with_an_id(): void
    {
        $sent = $this->plugin()->send(new OutgoingMessage('sandbox-'.bin2hex(random_bytes(8)), MessageChannel::Text, MessageRecipient::person($this->sandbox()['phone']), null, 'This text checks that the plugin sends through Twilio.'));

        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertMatchesRegularExpression(TwilioPlugin::MESSAGE_SID, $sent->outsideMessageId);
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     */
    private function plugin(): TwilioPlugin
    {
        return new TwilioPlugin(
            new PluginContext('Twilio', new PluginSettings($this->sandbox()['settings']), new MemoryPluginStore),
            $this->app->make(TwilioApi::class),
            new RecordingDeliveryReports,
            new RecordingTextReplies,
            $this->app->make(ClockInterface::class),
            new MemoryLogger,
        );
    }

    /**
     * The sandbox's settings and the tester's number; the test is skipped when none is given.
     *
     * @return array{settings: array<string, string|int>, phone: string}
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.Twilio');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null) || ! is_string($sandbox['phone'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_TWILIO is not set to the sandbox\'s settings and a number the tester holds.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && (is_string($value) || is_int($value))) {
                $settings[$key] = $value;
            }
        }

        return ['settings' => $settings, 'phone' => $sandbox['phone']];
    }
}
