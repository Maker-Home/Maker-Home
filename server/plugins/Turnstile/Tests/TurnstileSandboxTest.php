<?php

declare(strict_types=1);

namespace Plugins\Turnstile\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Plugins\Turnstile\TurnstileApi;
use Plugins\Turnstile\TurnstilePlugin;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The Turnstile plugin against Cloudflare itself, in the sandbox group, which the default run leaves out:
 * run on purpose with `mh test sandbox`, with `MH_SANDBOX_TURNSTILE` set to any value. It uses Cloudflare's
 * documented test keys, which need no account (developers.cloudflare.com/turnstile/troubleshooting/testing/):
 * the secret keys that always pass and always fail, with the dummy token the test site keys give.
 * Skipped when it is not set.
 *
 * It asks only what the test keys are documented to send back: whether Cloudflare takes the secret key,
 * and `success` for the dummy token. The same testing page says the test keys' answer carries no `action`
 * and no `cdata`, so the plugin's own verdict on the dummy token never passes; whether an answer passes
 * is tested by scripted answers alone ({@see RecordedTurnstile}).
 *
 * This comment is the plugin's own list of what is still to confirm (docs/design.md R365): each point is
 * built to Cloudflare's documentation, its scripted answer says what the documentation says, and only
 * Cloudflare can show it.
 *
 * 1. That a token that is no real one is answered `invalid-input-response`, with the secret key taken, as
 *    the self test reads it; and that a refusal comes with status 200.
 * 2. That `remoteip` and `idempotency_key` are taken in a form post as in JSON.
 * 3. That the widget draws under the frontend's content security policy, which allows Cloudflare's address
 *    for scripts and frames alone and no inline style; that its script works when a page inserts it
 *    itself; and that `challenge_ts` is in UTC.
 * 4. The exact form of a real site key, which the plugin holds only to letters, digits, `_` and `-`.
 */
#[Group('sandbox')]
final class TurnstileSandboxTest extends TestCase
{
    /** Cloudflare's test site key that always passes. */
    private const string PASSING_SITE_KEY = '1x00000000000000000000AA';

    /** Cloudflare's test secret key that always passes. */
    private const string PASSING_SECRET_KEY = '1x0000000000000000000000000000000AA';

    /** Cloudflare's test secret key that always fails. */
    private const string FAILING_SECRET_KEY = '2x0000000000000000000000000000000AA';

    /** The token Cloudflare's test site keys give. */
    private const string DUMMY_TOKEN = 'XXXX.DUMMY.TOKEN.XXXX';

    /**
     * Its own test passes with the test keys.
     */
    public function test_its_own_test_passes_with_the_test_keys(): void
    {
        $outcome = $this->plugin(self::PASSING_SECRET_KEY)->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * Cloudflare answers the dummy token as passed with the passing secret key and not with the failing one.
     */
    public function test_cloudflare_passes_the_dummy_token_with_the_passing_secret_key_and_not_with_the_failing_one(): void
    {
        $this->plugin(self::PASSING_SECRET_KEY);
        $api = $this->app->make(TurnstileApi::class);

        [$passingStatus, $passing] = $api->verify(['secret' => self::PASSING_SECRET_KEY, 'response' => self::DUMMY_TOKEN]);
        [, $failing] = $api->verify(['secret' => self::FAILING_SECRET_KEY, 'response' => self::DUMMY_TOKEN]);

        $this->assertSame(200, $passingStatus);
        $this->assertTrue(($passing['success'] ?? null) === true, (string) json_encode($passing['error-codes'] ?? null));
        $this->assertTrue(($failing['success'] ?? null) === false);
    }

    /**
     * The plugin with a test secret key, made as the registry makes it.
     *
     * @param  string  $secretKey  The test secret key.
     */
    private function plugin(string $secretKey): TurnstilePlugin
    {
        if ($this->app->make(Repository::class)->get('sandbox.Turnstile') === null) {
            $this->markTestSkipped('MH_SANDBOX_TURNSTILE is not set.');
        }

        return new TurnstilePlugin(
            new PluginContext('Turnstile', new PluginSettings(['siteKey' => self::PASSING_SITE_KEY, 'secretKey' => $secretKey]), new MemoryPluginStore),
            $this->app->make(TurnstileApi::class),
            $this->app->make(ClockInterface::class),
            new MemoryLogger,
        );
    }
}
