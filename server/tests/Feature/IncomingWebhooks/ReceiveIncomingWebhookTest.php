<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Integrations\ProviderState;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use Illuminate\Support\Facades\DB;
use Tests\Support\Integrations\ScriptedProvider;

/**
 * The operation receiveIncomingWebhook (docs/design.md INT-9, SEC-26, OPS-13, D164, LOG-3): a call is
 * proven by its provider, stored as it arrived, answered at once, and a job that names its record is
 * pushed; an unproven call is refused and stored as refused; a provider that is off, receives no calls or
 * does not fit has no address at all; the body never reaches the log.
 */
final class ReceiveIncomingWebhookTest extends IncomingWebhooksTestCase
{
    public function test_a_proven_call_is_stored_waiting_answered_at_once_and_a_job_names_its_record(): void
    {
        $provider = $this->receiver();

        $response = $this->signed($provider, ['record' => 'subscription-1', 'id' => 'call-1']);

        $response->assertStatus(204)->assertContent('');
        $rows = $this->rows($provider);
        $this->assertCount(1, $rows);
        $this->assertSame(['waiting', true, 'subscription-1', 0, null], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->record_key, (int) $rows[0]->attempts, $rows[0]->last_error]);
        $this->assertSame((string) json_encode(['record' => 'subscription-1', 'id' => 'call-1']), base64_decode((string) $rows[0]->body_base64, true));
        $jobs = $this->jobsOf($provider->id->value);
        $this->assertCount(1, $jobs);
        $this->assertSame('subscription-1', $jobs[0]->recordKey);
        $this->assertSame([], $this->script->processed[$provider->name()] ?? [], 'Nothing is processed before the answer.');
    }

    public function test_an_unproven_call_is_refused_and_stored_as_refused_with_no_job(): void
    {
        $provider = $this->receiver();
        $body = (string) json_encode(['record' => 'subscription-2', 'id' => 'call-2']);

        $forged = $this->sendCall($provider->id, $body, [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, 'a-guessed-secret')]);
        $unsigned = $this->sendCall($provider->id, $body);

        $forged->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $unsigned->assertStatus(401);
        $rows = $this->rows($provider);
        $this->assertCount(2, $rows, 'A refused call is kept through the rollback of the refusal.');
        $this->assertSame(['refused', false, null, 'Not proven: The signature is not valid.'], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->record_key, $rows[0]->last_error]);
        $this->assertSame([], $this->jobsOf($provider->id->value));
    }

    public function test_a_provider_that_is_off_receives_no_calls_or_does_not_fit_has_no_address(): void
    {
        $off = $this->receiver(state: ProviderState::Off);
        $noWebhook = $this->enable($this->placeProvider(['webhook' => null]));
        $unfit = $this->provider($this->placeProvider(['contractVersion' => '9']));
        $body = (string) json_encode(['record' => 'r', 'id' => 'c']);
        $signature = [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, self::SECRET)];

        $answers = [
            $this->sendCall($off->id, $body, $signature),
            $this->sendCall($noWebhook->id, $body, $signature),
            $this->sendCall($unfit->id, $body, $signature),
            $this->sendCall($this->ids->next(), $body, $signature),
        ];

        foreach ($answers as $answer) {
            $answer->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->assertSame($answers[3]->getContent(), $answers[0]->getContent());
        $this->assertSame([], $this->rows($off));
        $this->assertSame([], $this->rows($noWebhook));
    }

    public function test_the_body_is_taken_as_it_arrived_whatever_its_type_and_never_logged(): void
    {
        $provider = $this->receiver();
        $marker = 'payer-address-'.$this->ids->next()->value;
        $body = '{"record":"r3","id":"c3","payer":"'.$marker.'"}  ';

        $this->sendCall($provider->id, $body, [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, self::SECRET)], 'text/plain')->assertStatus(204);
        $this->workCalls($provider->id);

        $rows = $this->rows($provider);
        $this->assertSame($body, base64_decode((string) $rows[0]->body_base64, true));
        $this->assertSame(['text/plain', 'processed'], [$rows[0]->content_type, $rows[0]->state]);
        $this->assertSame(0, DB::table('log_entries')->where('message', 'like', '%'.$marker.'%')->orWhere('context', 'like', '%'.$marker.'%')->count());
        $this->assertStringNotContainsString($marker, (string) file_get_contents((string) getenv('MH_LOG_FILE')));
    }

    public function test_a_query_field_is_refused(): void
    {
        $provider = $this->receiver();
        $body = (string) json_encode(['record' => 'r4', 'id' => 'c4']);
        $server = $this->transformHeadersToServerVars([ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, self::SECRET)]);
        $server['CONTENT_TYPE'] = 'application/json';

        $response = $this->call('POST', '/api/v1/providers/'.$provider->id->value.'/incomingWebhooks?debug=1', [], [], [], $server, $body);

        $this->assertAnswersAsDeclared($response);
        $response->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['debug']]]);
        $this->assertSame([], $this->rows($provider));
    }

    public function test_a_call_proven_only_by_asking_back_is_stored_unproven_for_the_job(): void
    {
        $provider = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);

        $this->sendCall($provider->id, (string) json_encode(['record' => 'r5', 'id' => 'c5', 'unsigned' => true]))->assertStatus(204);

        $rows = $this->rows($provider);
        $this->assertSame(['waiting', false, 'r5'], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->record_key]);
        $this->assertCount(1, $this->jobsOf($provider->id->value));
    }

    public function test_a_provider_that_throws_at_the_door_is_answered_unavailable_its_fault_kept_and_nothing_stored(): void
    {
        $provider = $this->receiver();
        $this->script->misbehave($provider->name(), 'prove', 'throw');

        $this->signed($provider, ['record' => 'r6', 'id' => 'c6'])->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame([], $this->rows($provider));
        $this->assertSame(['threw'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->pluck('kind')->all());
    }

    /**
     * The jobs pushed for a provider's calls, oldest first.
     *
     * @param  string  $providerId  The provider's public id.
     * @return list<WorkIncomingWebhooks>
     */
    private function jobsOf(string $providerId): array
    {
        $jobs = [];
        foreach (DB::table('jobs')->orderBy('id')->pluck('payload') as $payload) {
            $decoded = json_decode((string) $payload, true);
            $command = is_array($decoded) && is_array($decoded['data'] ?? null) && is_string($decoded['data']['command'] ?? null) ? unserialize($decoded['data']['command']) : null;
            if ($command instanceof WorkIncomingWebhooks && $command->providerId === $providerId) {
                $jobs[] = $command;
            }
        }

        return $jobs;
    }
}
