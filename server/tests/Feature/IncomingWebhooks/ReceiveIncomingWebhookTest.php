<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\CallerIdentifier;
use App\Contracts\IncomingWebhooks\SenderCallIds;
use App\Enums\Integrations\ProviderState;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\IncomingWebhooks\SenderCallIdColumn;
use App\Services\SignIn\PassportCallerIdentifier;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\IncomingWebhooks\StatedSenderCallIds;
use Tests\Support\Integrations\ScriptedProvider;
use Tests\Support\RateLimits\LimiterStore;

/**
 * The operation receiveIncomingWebhook (docs/design.md INT-9, SEC-26, OPS-13, D164, LOG-3): a call is
 * proven by its provider, stored as it arrived, answered at once, and a job that names its record is
 * pushed, and a second arrival of a call its sender names is answered as taken and is neither stored nor
 * worked again; an unproven call is refused, stored as refused and counted as a refused credential is, and past
 * the count for its address leaves nothing, while a proven call is stored whatever the count; a provider that is off, receives no calls or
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

    public function test_a_second_arrival_of_a_call_its_sender_names_is_answered_as_taken_and_neither_stored_nor_worked_again(): void
    {
        $provider = $this->receiver();
        $call = ['record' => 'subscription-9', 'id' => 'call-9', 'senderId' => 'Ev0123ABCDEF'];

        $first = $this->signed($provider, $call);
        $again = $this->signed($provider, $call);
        $another = $this->signed($provider, ['record' => 'subscription-9', 'id' => 'call-10', 'senderId' => 'Ev0123ABCDEG']);
        $unnamed = $this->signed($provider, ['record' => 'subscription-9', 'id' => 'call-11']);
        $unnamedAgain = $this->signed($provider, ['record' => 'subscription-9', 'id' => 'call-11']);

        foreach ([$first, $again, $another, $unnamed, $unnamedAgain] as $response) {
            $response->assertStatus(204);
        }
        $this->assertSame(['Ev0123ABCDEF', 'Ev0123ABCDEG', null, null], array_column($this->rows($provider), 'sender_call_id'), 'The second arrival is not stored; a call whose sender names no id is stored each time, as before.');
        $this->assertCount(4, $this->jobsOf($provider->id->value), 'Nothing is pushed for the second arrival.');
        $other = $this->receiver();
        $this->signed($other, $call)->assertStatus(204);
        $this->assertCount(1, $this->rows($other), 'A sender\'s id is unique for its provider only.');
    }

    public function test_while_the_column_for_the_sender_s_id_is_pending_every_proven_call_is_stored_with_none(): void
    {
        $this->assertTrue($this->app->make(SenderCallIdColumn::class)->areKept(), 'The column is there once its migration is applied.');
        $this->app->instance(SenderCallIds::class, new StatedSenderCallIds(false));
        $provider = $this->receiver();
        $call = ['record' => 'subscription-8', 'id' => 'call-8', 'senderId' => 'Ev0123PENDING'];

        $this->signed($provider, $call)->assertStatus(204);
        $this->signed($provider, $call)->assertStatus(204);

        $this->assertSame([null, null], array_column($this->rows($provider), 'sender_call_id'), 'No id is written and none is looked for, so both arrivals are stored as before the column.');
        $this->assertCount(2, $this->jobsOf($provider->id->value));
    }

    public function test_the_sender_s_id_is_unique_for_its_provider_in_the_table_itself(): void
    {
        $indexes = DB::table('pg_indexes')->where('tablename', 'incoming_webhooks')->pluck('indexdef')->all();

        $this->assertNotSame([], array_filter($indexes, static fn (string $definition): bool => str_starts_with($definition, 'CREATE UNIQUE INDEX') && str_contains($definition, '(provider_id, sender_call_id)')));
    }

    public function test_a_proven_call_its_provider_gives_an_answer_for_is_answered_with_it_and_an_unproven_one_is_not(): void
    {
        $provider = $this->receiver(['abilities' => ['carriesEmail', 'answersWithText']]);
        $body = (string) json_encode(['record' => 'addressCheck', 'id' => 'check-1', 'answer' => 'the-challenge']);

        $answered = $this->signed($provider, ['record' => 'addressCheck', 'id' => 'check-1', 'answer' => 'the-challenge']);
        $forged = $this->sendCall($provider->id, $body, [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, 'a-guessed-secret')]);

        $answered->assertStatus(200)->assertContent('the-challenge');
        $this->assertStringStartsWith('text/plain', (string) $answered->headers->get('Content-Type'));
        $this->assertSame('waiting', $this->rows($provider)[0]->state, 'It is stored and worked as any proven call is.');
        $forged->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertStringNotContainsString('the-challenge', (string) $forged->getContent());
    }

    public function test_an_answer_from_a_provider_that_does_not_declare_it_answers_so_is_its_fault_and_never_sent(): void
    {
        $provider = $this->receiver();

        $response = $this->signed($provider, ['record' => 'addressCheck', 'id' => 'check-2', 'answer' => 'the-challenge']);

        $response->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertStringNotContainsString('the-challenge', (string) $response->getContent());
        $this->assertSame(['nonsense'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->pluck('kind')->all());
        $this->assertSame([], $this->rows($provider), 'Nothing is stored.');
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

    public function test_a_call_carrying_an_authorization_header_of_its_own_reaches_its_provider_and_is_no_refused_credential(): void
    {
        $this->app->instance(CallerIdentifier::class, $this->app->make(PassportCallerIdentifier::class));
        $provider = $this->receiver();
        $address = '2001:db8:3:'.bin2hex(random_bytes(2)).'::7';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $body = (string) json_encode(['record' => 'subscription-7', 'id' => 'call-7']);

        $response = $this->sendCall($provider->id, $body, [
            ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, self::SECRET),
            'Authorization' => 'Basic '.base64_encode('sender:its-own-secret'),
            KeyOnlyCallerIdentifier::KEY_HEADER => 'mhk_not-a-key-of-this-api',
        ]);

        $response->assertStatus(204);
        $this->assertSame(['waiting', true], [$this->rows($provider)[0]->state, (bool) $this->rows($provider)[0]->proven]);
        $this->assertSame(0, DB::table('security_events')->where('subject', IpAddress::parse($address)?->countedAs())->count());
    }

    /**
     * The two stores a count may be kept in.
     *
     * @return array<string, array{string}>
     */
    public static function stores(): array
    {
        return ['the database store, as the server counts' => ['database'], 'a store no rollback reaches' => ['array']];
    }

    #[DataProvider('stores')]
    public function test_an_unproven_call_is_counted_once_against_the_address_and_past_the_setting_a_proven_call_is_still_stored_and_an_unproven_one_leaves_nothing(string $store): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        LimiterStore::use($this->app, $store);
        $provider = $this->receiver();
        $address = '2001:db8:2:'.bin2hex(random_bytes(2)).'::7';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        for ($call = 1; $call <= RateLimitSettings::DEFAULT_BAD_CREDENTIAL_PER_MINUTE; $call++) {
            $this->sendCall($provider->id, '{"record":"counted"}')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        }
        $body = (string) json_encode(['record' => 'counted', 'id' => 'genuine']);
        $genuine = $this->sendCall($provider->id, $body, [ScriptedProvider::SIGNATURE => ScriptedProvider::signature($body, self::SECRET)]);
        $limited = $this->sendCall($provider->id, '{"record":"counted"}');

        $genuine->assertStatus(204);
        $limited->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
        $subject = IpAddress::parse($address)?->countedAs();
        $this->assertSame(RateLimitSettings::DEFAULT_BAD_CREDENTIAL_PER_MINUTE, (int) DB::table('security_events')->where('kind', 'badCredential')->where('subject', $subject)->sum('count'), 'Each refused call is one security event, kept through the refusal\'s rollback.');
        $rows = $this->rows($provider);
        $this->assertCount(RateLimitSettings::DEFAULT_BAD_CREDENTIAL_PER_MINUTE + 1, $rows, 'An unproven call past the limit leaves no row.');
        $this->assertSame(['waiting', true], [$rows[RateLimitSettings::DEFAULT_BAD_CREDENTIAL_PER_MINUTE]->state, (bool) $rows[RateLimitSettings::DEFAULT_BAD_CREDENTIAL_PER_MINUTE]->proven], 'A proven call is stored whatever the count of its sending address, which others share.');
        $this->assertCount(1, $this->jobsOf($provider->id->value));
        $this->assertSame([$subject], array_values(array_unique(DB::table('incoming_webhooks')->where('provider_id', $provider->recordId)->pluck('caller_address')->all())), 'Each stored call keeps its address as the limit counts it.');
    }

    public function test_past_the_count_a_call_to_be_asked_back_whose_signature_verified_is_stored_and_an_unsigned_one_is_not(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $provider = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:2:'.bin2hex(random_bytes(2)).'::9']);
        for ($call = 1; $call <= RateLimitSettings::DEFAULT_BAD_CREDENTIAL_PER_MINUTE; $call++) {
            $this->sendCall($provider->id, '{"record":"counted"}')->assertStatus(401);
        }

        $signed = $this->signed($provider, ['record' => 'subscription', 'id' => 'confirm', 'askBack' => true]);
        $unsigned = $this->sendCall($provider->id, (string) json_encode(['record' => 'subscription', 'id' => 'bare', 'unsigned' => true]));

        $signed->assertStatus(204);
        $unsigned->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $stored = array_values(array_filter($this->rows($provider), static fn (\stdClass $row): bool => $row->state === 'waiting'));
        $this->assertSame([['subscription', false]], array_map(static fn (\stdClass $row): array => [$row->record_key, (bool) $row->proven], $stored), 'The signed call waits to be asked back; the unsigned one leaves no row.');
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
