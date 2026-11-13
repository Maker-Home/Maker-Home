<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Integrations\ProviderState;
use App\Support\Integrations\InstalledProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\Integrations\ScriptedProvider;

/**
 * The base of the incoming webhooks tests: a scripted provider of each test's own that receives calls,
 * enabled with a signing secret, and calls sent to it as its outside system sends them.
 */
abstract class IncomingWebhooksTestCase extends IntegrationsTestCase
{
    /** The signing secret each test's provider is given. */
    protected const string SECRET = 'webhook-signing-secret';

    /**
     * Send every call of the test from an address of its own, so the unproven calls one test makes, each
     * counted against its address as a refused credential, never reach another test's limit.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:2:'.bin2hex(random_bytes(2)).'::'.bin2hex(random_bytes(2))]);
    }

    /**
     * A provider of the test's own that receives calls, in a state, with its signing secret set.
     *
     * @param  array<string, mixed>  $changes  What differs from the scripted provider's manifest.
     * @param  ProviderState  $state  Its state.
     */
    protected function receiver(array $changes = [], ProviderState $state = ProviderState::InUse): InstalledProvider
    {
        return $this->enable($this->placeProvider($changes), $state, ['signingSecret' => self::SECRET]);
    }

    /**
     * Send a call signed with the provider's secret.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  array<string, mixed>  $data  The body's fields.
     * @return TestResponse<Response>
     */
    protected function signed(InstalledProvider $provider, array $data): TestResponse
    {
        $body = (string) json_encode($data);

        return $this->sendCall($provider->id, $body, [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, self::SECRET)]);
    }

    /**
     * The provider's stored calls, in the order they arrived.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return list<\stdClass>
     */
    protected function rows(InstalledProvider $provider): array
    {
        return array_values(DB::table('incoming_webhooks')->where('provider_id', $provider->recordId)->orderBy('id')->get()->all());
    }
}
