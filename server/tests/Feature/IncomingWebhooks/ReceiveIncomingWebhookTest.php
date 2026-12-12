<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\CallerIdentifier;
use App\Contracts\Capabilities\WebhookResponse;
use App\Contracts\IncomingWebhooks\WebhookEventIds;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Integrations\PluginState;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookDigestKey;
use App\Services\IncomingWebhooks\SenderCallIdColumn;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignIn\PassportCallerIdentifier;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\MasterKey;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\IncomingWebhooks\StatedWebhookEventIds;
use Tests\Support\Integrations\ScriptedPlugin;
use Tests\Support\RateLimits\LimiterStore;
use Tests\Support\StaticSettings;
use Tests\Support\TableText;

/**
 * The operation receiveIncomingWebhook (docs/design.md INT-9, SEC-26, OPS-13, D164, LOG-3): a call is
 * proven by its plugin, stored as it arrived, answered at once, and a job that names its record is
 * pushed, and a second arrival of a call its sender names is answered as taken and is neither stored nor
 * worked again; an unproven call is refused, stored as refused and counted as a refused credential is, a
 * failure of the incoming notification class against its address, and past the class's failure number it
 * leaves nothing, while a proven call is stored and processed whatever the count; an unsigned
 * call to be asked back is counted as it is stored, its count taken back once it is proven, held to a
 * size of its own, and not taken while its plugin has as many unproven calls waiting as it may; a plugin that is off, receives no calls or
 * does not fit has no address at all; the body never reaches the log.
 */
final class ReceiveIncomingWebhookTest extends IncomingWebhooksTestCase
{
    public function test_a_proven_call_is_stored_waiting_answered_at_once_and_a_job_names_its_record(): void
    {
        $plugin = $this->receiver();

        $response = $this->signed($plugin, ['record' => 'subscription-1', 'id' => 'call-1']);

        $response->assertStatus(204)->assertContent('');
        $rows = $this->rows($plugin);
        $this->assertCount(1, $rows);
        $this->assertSame(['waiting', true, $this->recordKey('subscription-1'), 0, null], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->record_key, (int) $rows[0]->attempts, $rows[0]->last_error]);
        $this->assertSame((string) json_encode(['record' => 'subscription-1', 'id' => 'call-1']), $this->keptBody($rows[0]));
        $jobs = $this->jobsOf($plugin->id->value);
        $this->assertCount(1, $jobs);
        $this->assertSame($this->recordKey('subscription-1'), $jobs[0]->recordKey);
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? [], 'Nothing is processed before the answer.');
    }

    public function test_a_record_s_key_is_stored_and_queued_as_a_keyed_digest_never_as_the_key(): void
    {
        $plugin = $this->receiver();
        $token = 'card_'.$this->ids->next()->value;

        $this->signed($plugin, ['record' => $token, 'id' => 'about-a-card'])->assertStatus(204);

        $row = $this->rows($plugin)[0];
        $this->assertSame($this->recordKey($token), $row->record_key);
        $this->assertSame(64, strlen((string) $row->record_key), 'A digest, in hexadecimal.');
        $this->assertNotSame($token, $row->record_key);
        $this->assertNotSame(hash('sha256', $token), $row->record_key, 'A digest with no key could be confirmed by anyone who holds a candidate token.');
        $this->assertNotSame(hash_hmac('sha256', $token, MasterKey::fromText('9:'.bin2hex(random_bytes(MasterKey::BYTES)))->derive((new KeyPurpose(IncomingWebhookDigestKey::FIRST_KEY_PURPOSE_NAME, 1))->context(1))), $row->record_key, 'It is keyed by the install\'s own secret.');
        $this->assertSame([$this->recordKey($token)], array_map(static fn (WorkIncomingWebhooks $job): string => $job->recordKey, $this->jobsOf($plugin->id->value)));
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%'.$token.'%')->count(), 'No queued job carries the key.');
        $this->assertSame(0, DB::table('incoming_webhooks')->where('record_key', $token)->count());
        $this->workCalls($plugin->id);
        $this->assertSame(['about-a-card'], $this->script->processed[$plugin->name()], 'The job works the call by the digest.');
    }

    public function test_a_second_arrival_of_a_call_its_sender_names_is_answered_as_taken_and_neither_stored_nor_worked_again(): void
    {
        $plugin = $this->receiver();
        $call = ['record' => 'subscription-9', 'id' => 'call-9', 'senderId' => 'Ev0123ABCDEF'];

        $first = $this->signed($plugin, $call);
        $again = $this->signed($plugin, $call);
        $another = $this->signed($plugin, ['record' => 'subscription-9', 'id' => 'call-10', 'senderId' => 'Ev0123ABCDEG']);
        $unnamed = $this->signed($plugin, ['record' => 'subscription-9', 'id' => 'call-11']);
        $unnamedAgain = $this->signed($plugin, ['record' => 'subscription-9', 'id' => 'call-11']);

        foreach ([$first, $again, $another, $unnamed, $unnamedAgain] as $response) {
            $response->assertStatus(204);
        }
        $this->assertSame(['Ev0123ABCDEF', 'Ev0123ABCDEG', null, null], array_column($this->rows($plugin), 'sender_call_id'), 'The second arrival is not stored; a call whose sender names no id is stored each time, as before.');
        $this->assertCount(4, $this->jobsOf($plugin->id->value), 'Nothing is pushed for the second arrival.');
        $other = $this->receiver();
        $this->signed($other, $call)->assertStatus(204);
        $this->assertCount(1, $this->rows($other), 'A sender\'s id is unique for its plugin only.');
    }

    public function test_while_the_column_for_the_sender_s_id_is_pending_every_proven_call_is_stored_with_none(): void
    {
        $this->assertTrue($this->app->make(SenderCallIdColumn::class)->isKept(), 'The column is there once its migration is applied.');
        $this->swap(WebhookEventIds::class, new StatedWebhookEventIds(false));
        $plugin = $this->receiver();
        $call = ['record' => 'subscription-8', 'id' => 'call-8', 'senderId' => 'Ev0123PENDING'];

        $this->signed($plugin, $call)->assertStatus(204);
        $this->signed($plugin, $call)->assertStatus(204);

        $this->assertSame([null, null], array_column($this->rows($plugin), 'sender_call_id'), 'No id is written and none is looked for, so both arrivals are stored as before the column.');
        $this->assertCount(2, $this->jobsOf($plugin->id->value));
    }

    public function test_the_sender_s_id_is_unique_for_its_plugin_in_the_table_itself(): void
    {
        $indexes = DB::table('pg_indexes')->where('tablename', 'incoming_webhooks')->pluck('indexdef')->all();

        $this->assertNotSame([], array_filter($indexes, static fn (string $definition): bool => str_starts_with($definition, 'CREATE UNIQUE INDEX') && str_contains($definition, '(plugin_id, sender_call_id)')));
    }

    public function test_a_proven_call_its_plugin_gives_an_answer_for_is_answered_with_it_and_an_unproven_one_is_not(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'respondsWithBody']]);
        $body = (string) json_encode(['record' => 'addressCheck', 'id' => 'check-1', 'answer' => 'the-challenge']);

        $answered = $this->signed($plugin, ['record' => 'addressCheck', 'id' => 'check-1', 'answer' => 'the-challenge']);
        $forged = $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, 'a-guessed-secret')]);

        $answered->assertStatus(200)->assertContent('the-challenge');
        $this->assertStringStartsWith('text/plain', (string) $answered->headers->get('Content-Type'));
        $this->assertSame('waiting', $this->rows($plugin)[0]->state, 'It is stored and worked as any proven call is.');
        $forged->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertStringNotContainsString('the-challenge', (string) $forged->getContent());
    }

    public function test_an_answer_a_plugin_gives_as_xml_is_sent_byte_for_byte_as_xml_and_not_written_as_json(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesText', 'respondsWithBody']]);
        $document = '<?xml version="1.0" encoding="UTF-8"?><Response></Response>';

        $answered = $this->signed($plugin, ['record' => 'reply', 'id' => 'reply-1', 'answer' => $document, 'answerAsXml' => true]);

        $answered->assertStatus(200);
        $this->assertSame($document, $answered->getContent(), 'The document goes out exactly as the plugin gave it: none of its <, > or & is written as an escape, as the JSON answers are.');
        $this->assertSame(WebhookResponse::XML_TYPE, $answered->headers->get('Content-Type'));
    }

    public function test_an_answer_from_a_plugin_that_does_not_declare_it_answers_so_is_its_fault_and_never_sent(): void
    {
        $plugin = $this->receiver();

        $response = $this->signed($plugin, ['record' => 'addressCheck', 'id' => 'check-2', 'answer' => 'the-challenge']);

        $response->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertStringNotContainsString('the-challenge', (string) $response->getContent());
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
        $this->assertSame([], $this->rows($plugin), 'Nothing is stored.');
    }

    public function test_an_unproven_call_is_refused_and_stored_as_refused_with_no_job(): void
    {
        $plugin = $this->receiver();
        $body = (string) json_encode(['record' => 'subscription-2', 'id' => 'call-2']);

        $forged = $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, 'a-guessed-secret')]);
        $unsigned = $this->sendCall($plugin->id, $body);

        $forged->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $unsigned->assertStatus(401);
        $rows = $this->rows($plugin);
        $this->assertCount(2, $rows, 'A refused call is kept through the rollback of the refusal.');
        $this->assertSame(['refused', false, null, 'Not proven: The signature is not valid.'], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->record_key, $rows[0]->last_error]);
        $this->assertSame([], $this->jobsOf($plugin->id->value));
    }

    public function test_a_call_carrying_an_authorization_header_of_its_own_reaches_its_plugin_and_is_no_refused_credential(): void
    {
        $this->swap(CallerIdentifier::class, $this->app->make(PassportCallerIdentifier::class));
        $plugin = $this->receiver();
        $address = '2001:db8:3:'.bin2hex(random_bytes(2)).'::7';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $body = (string) json_encode(['record' => 'subscription-7', 'id' => 'call-7']);

        $response = $this->sendCall($plugin->id, $body, [
            ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET),
            'Authorization' => 'Basic '.base64_encode('sender:its-own-secret'),
            KeyOnlyCallerIdentifier::KEY_HEADER => 'mhk_not-a-key-of-this-api',
        ]);

        $response->assertStatus(204);
        $this->assertSame(['waiting', true], [$this->rows($plugin)[0]->state, (bool) $this->rows($plugin)[0]->proven]);
        $this->assertSame(0, DB::table('security_events')->where('subject', IpAddress::parse($address)?->countedAs())->count());
    }

    /**
     * The incoming notification class's failure number as it is declared.
     */
    private static function failures(): int
    {
        return RateLimitSettings::defaultFailuresPerMinute(RateLimitClass::IncomingNotification);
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
        $this->travelTo(now()->startOfHour()->addMinutes(10)->addSeconds(15));
        $this->freezeTime();
        LimiterStore::use($this->app, $store);
        $plugin = $this->receiver();
        $address = '2001:db8:2:'.bin2hex(random_bytes(2)).'::7';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        for ($call = 1; $call <= self::failures(); $call++) {
            $this->sendCall($plugin->id, '{"record":"counted"}')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        }
        $body = (string) json_encode(['record' => 'counted', 'id' => 'genuine']);
        $genuine = $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)]);
        $limited = $this->sendCall($plugin->id, '{"record":"counted"}');

        $genuine->assertStatus(204);
        $limited->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame('45', $limited->headers->get('Retry-After'), 'The wait is the seconds to the end of the minute.');
        $subject = IpAddress::parse($address)?->countedAs();
        $this->assertSame(1, (int) DB::table('security_events')->where('type', 'failureLimitReached')->where('subject', $subject)->sum('count'), 'The refused call that reaches the number is written once.');
        $this->assertSame(self::failures(), (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', $subject)->sum('count'), 'Each refused call is one security event, kept through the refusal\'s rollback.');
        $rows = $this->rows($plugin);
        $this->assertCount(self::failures() + 1, $rows, 'An unproven call past the limit leaves no row.');
        $this->assertSame(['waiting', true], [$rows[self::failures()]->state, (bool) $rows[self::failures()]->proven], 'A proven call is stored whatever the count of its sending address, which others share.');
        $this->assertCount(1, $this->jobsOf($plugin->id->value));
        $this->assertSame([$subject], array_values(array_unique(DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->pluck('caller_address')->all())), 'Each stored call keeps its address as the limit counts it.');
        $this->workCalls($plugin->id);
        $this->assertSame('processed', $this->rows($plugin)[self::failures()]->state, 'The proven call is processed.');
        $signature = ScriptedPlugin::signature($body, self::SECRET);
        foreach ([self::SECRET, $signature] as $secret) {
            $this->assertFalse(TableText::anyHolds(['incoming_webhooks', 'security_events', 'log_entries'], $secret), 'No row, event or log line holds the call\'s signature or its plugin\'s secret.');
            $this->assertStringNotContainsString($secret, (string) file_get_contents((string) getenv('MH_LOG_FILE')));
        }
    }

    public function test_the_classs_own_failure_number_is_what_holds_the_door(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $this->freezeTime();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::IncomingNotification), 2);
        $this->swap(SettingsReader::class, $settings);
        $this->app->forgetInstance(SourceLimiter::class);
        $this->app->forgetInstance(FailureLimit::class);
        $plugin = $this->receiver();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:2:'.bin2hex(random_bytes(2)).'::d']);

        $this->sendCall($plugin->id, '{"record":"counted"}')->assertStatus(401);
        $this->sendCall($plugin->id, '{"record":"counted"}')->assertStatus(401);

        $this->sendCall($plugin->id, '{"record":"counted"}')->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertCount(2, $this->rows($plugin));
    }

    public function test_past_the_count_a_call_to_be_asked_back_whose_signature_verified_is_stored_and_an_unsigned_one_is_not(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:2:'.bin2hex(random_bytes(2)).'::9']);
        for ($call = 1; $call <= self::failures(); $call++) {
            $this->sendCall($plugin->id, '{"record":"counted"}')->assertStatus(401);
        }

        $signed = $this->signed($plugin, ['record' => 'subscription', 'id' => 'confirm', 'askBack' => true]);
        $unsigned = $this->sendCall($plugin->id, (string) json_encode(['record' => 'subscription', 'id' => 'bare', 'unsigned' => true]));

        $signed->assertStatus(204);
        $unsigned->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $stored = array_values(array_filter($this->rows($plugin), static fn (\stdClass $row): bool => $row->state === 'waiting'));
        $this->assertSame([[$this->recordKey('subscription'), false]], array_map(static fn (\stdClass $row): array => [$row->record_key, (bool) $row->proven], $stored), 'The signed call waits to be asked back; the unsigned one leaves no row.');
    }

    public function test_an_unsigned_call_to_be_asked_back_is_counted_as_it_is_stored_and_its_count_is_taken_back_once_it_is_proven(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $address = '2001:db8:2:'.bin2hex(random_bytes(2)).'::b';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        for ($call = 1; $call <= self::failures(); $call++) {
            $this->sendCall($plugin->id, (string) json_encode(['record' => "r{$call}", 'id' => "c{$call}", 'unsigned' => true]))->assertStatus(204);
        }

        $this->sendCall($plugin->id, (string) json_encode(['record' => 'past', 'id' => 'past', 'unsigned' => true]))->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(0, (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', IpAddress::parse($address)?->countedAs())->sum('count'), 'A call counted as it is stored is no refused credential.');
        $this->workCalls($plugin->id);

        $this->assertCount(self::failures(), $this->script->processed[$plugin->name()]);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'after', 'id' => 'after', 'unsigned' => true]))->assertStatus(204);
    }

    public function test_an_unsigned_call_to_be_asked_back_is_held_to_its_own_size_and_a_signed_one_to_the_door_s(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $padding = str_repeat('x', IncomingWebhookSettings::DEFAULT_UNPROVEN_BODY_BYTES);

        $unsigned = $this->sendCall($plugin->id, (string) json_encode(['record' => 'big', 'id' => 'u', 'unsigned' => true, 'padding' => $padding]));
        $signed = $this->signed($plugin, ['record' => 'big', 'id' => 's', 'askBack' => true, 'padding' => $padding]);

        $unsigned->assertStatus(413)->assertJsonPath('error.code', 'requestTooLarge');
        $signed->assertStatus(204);
        $this->assertSame([[$this->recordKey('big'), false, 's']], array_map(fn (\stdClass $row): array => [$row->record_key, (bool) $row->proven, json_decode((string) $this->keptBody($row), true)['id'] ?? null], $this->rows($plugin)), 'Only the signed one is stored.');
    }

    public function test_past_its_number_of_waiting_unproven_calls_a_plugin_s_door_answers_that_it_cannot_take_one_now(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $settings->set(IncomingWebhookSettings::UNPROVEN_WAITING_MAX, 2);
        $this->swap(SettingsReader::class, $settings);
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'w', 'id' => 'one', 'unsigned' => true]))->assertStatus(204);
        $this->signed($plugin, ['record' => 'w', 'id' => 'two', 'askBack' => true])->assertStatus(204);

        $third = $this->sendCall($plugin->id, (string) json_encode(['record' => 'w', 'id' => 'three', 'unsigned' => true]));
        $proven = $this->signed($plugin, ['record' => 'w', 'id' => 'proven']);

        $third->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $proven->assertStatus(204);
        $this->assertSame(['one', 'two', 'proven'], array_map(fn (\stdClass $row): ?string => json_decode((string) $this->keptBody($row), true)['id'] ?? null, $this->rows($plugin)), 'A proven call is stored whatever waits unproven.');
        $this->workCalls($plugin->id);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'w', 'id' => 'three', 'unsigned' => true]))->assertStatus(204);
    }

    public function test_a_plugin_that_is_off_receives_no_calls_or_does_not_fit_has_no_address(): void
    {
        $off = $this->receiver(state: PluginState::Off);
        $noWebhook = $this->enable($this->placePlugin(['webhook' => null]));
        $unfit = $this->plugin($this->placePlugin(['contractVersion' => '99']));
        $body = (string) json_encode(['record' => 'r', 'id' => 'c']);
        $signature = [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)];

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
        $plugin = $this->receiver();
        $marker = 'payer-address-'.$this->ids->next()->value;
        $body = '{"record":"r3","id":"c3","payer":"'.$marker.'"}  ';

        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)], 'text/plain')->assertStatus(204);
        $this->workCalls($plugin->id);

        $rows = $this->rows($plugin);
        $this->assertSame($body, $this->keptBody($rows[0]), 'What the receiver keeps of the call is stored as it gave it.');
        $this->assertStringNotContainsString($marker, (string) $rows[0]->kept_body, 'What is kept is stored encrypted.');
        $this->assertSame(['text/plain', 'processed'], [$rows[0]->content_type, $rows[0]->state]);
        $this->assertSame(0, DB::table('log_entries')->where('message', 'like', '%'.$marker.'%')->orWhere('context', 'like', '%'.$marker.'%')->count());
        $this->assertStringNotContainsString($marker, (string) file_get_contents((string) getenv('MH_LOG_FILE')));
    }

    public function test_a_query_field_is_refused(): void
    {
        $plugin = $this->receiver();
        $body = (string) json_encode(['record' => 'r4', 'id' => 'c4']);
        $server = $this->transformHeadersToServerVars([ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)]);
        $server['CONTENT_TYPE'] = 'application/json';

        $response = $this->call('POST', '/api/v1/plugins/'.$plugin->id->value.'/incomingWebhooks?debug=1', [], [], [], $server, $body);

        $this->assertRespondsAsDeclared($response);
        $response->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['debug']]]);
        $this->assertSame([], $this->rows($plugin));
    }

    public function test_a_call_proven_only_by_asking_back_is_stored_unproven_for_the_job(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);

        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r5', 'id' => 'c5', 'unsigned' => true]))->assertStatus(204);

        $rows = $this->rows($plugin);
        $this->assertSame(['waiting', false, $this->recordKey('r5')], [$rows[0]->state, (bool) $rows[0]->proven, $rows[0]->record_key]);
        $this->assertCount(1, $this->jobsOf($plugin->id->value));
    }

    public function test_a_plugin_that_throws_at_the_door_is_answered_unavailable_its_fault_kept_and_nothing_stored(): void
    {
        $plugin = $this->receiver();
        $this->script->misbehave($plugin->name(), 'prove', 'throw');

        $this->signed($plugin, ['record' => 'r6', 'id' => 'c6'])->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame([], $this->rows($plugin));
        $this->assertSame(['threw'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    /**
     * The jobs pushed for a plugin's calls, oldest first.
     *
     * @param  string  $pluginId  The plugin's public id.
     * @return list<WorkIncomingWebhooks>
     */
    private function jobsOf(string $pluginId): array
    {
        $jobs = [];
        foreach (DB::table('jobs')->orderBy('id')->pluck('payload') as $payload) {
            $decoded = json_decode((string) $payload, true);
            $command = is_array($decoded) && is_array($decoded['data'] ?? null) && is_string($decoded['data']['command'] ?? null) ? unserialize($decoded['data']['command']) : null;
            if ($command instanceof WorkIncomingWebhooks && $command->pluginId === $pluginId) {
                $jobs[] = $command;
            }
        }

        return $jobs;
    }
}
