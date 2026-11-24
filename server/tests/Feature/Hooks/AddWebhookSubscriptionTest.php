<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\Settings\ReencryptableStores;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\Support\MemoryLogger;

/**
 * The operation addWebhookSubscription (docs/design.md INT-8, REP-7, SEC-65, SEC-4, LOG-3): a
 * subscription is made, audited, and its signing secret shown in that answer and in nothing else; an
 * address the server may not call, and personal data without the permission to export it, are refused.
 */
final class AddWebhookSubscriptionTest extends HooksTestCase
{
    public function test_a_subscription_is_made_and_audited_and_its_secret_is_shown_once_and_in_nothing_else(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $calls = new FakeOutboundHttp;
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit, Permission::SystemWebhookSubscriptionView, Permission::SystemWebhookDeliveryView]);

        $response = $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['person.created', 'role.granted', 'person.created']], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $id = (string) $response->json('webhookSubscription.id');
        $secret = (string) $response->json('signingSecret');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        $this->assertSame([$this->listener, ['person.created', 'role.granted'], false, null], [
            $response->json('webhookSubscription.address'), $response->json('webhookSubscription.hooks'),
            $response->json('webhookSubscription.carriesPersonalData'), $response->json('webhookSubscription.lastDeliveredAt'),
        ]);
        $stored = (string) DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret');
        $this->assertStringStartsWith('{enc:', $stored, 'The secret is kept encrypted through the keyring.');
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertSame(['created'], DB::table('audit_entries')->where('record_type', 'webhookSubscription')->where('record_public_id', $id)->pluck('action')->all());

        $this->permissions->reach($adminId, $id);
        $this->app->instance(OutboundHttp::class, $calls);
        $read = $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/webhookSubscriptions?limit=200', headers: $as)->assertStatus(200);
        $this->announce(HookName::PersonCreated, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $this->assertCount(1, $calls->callsTo($this->listener));
        $deliveries = $this->callOperation('GET', '/api/v1/webhookDeliveries?webhookSubscriptionId='.$id, headers: $as)->assertStatus(200);
        $this->assertSame([], array_diff(array_keys((array) $read->json()), ['id', 'etag', 'address', 'hooks', 'carriesPersonalData', 'createdAt', 'updatedAt', 'lastDeliveredAt']));
        foreach ([$read, $list, $deliveries] as $later) {
            $this->assertStringNotContainsString($secret, (string) $later->getContent(), 'No later answer carries the secret.');
        }
        foreach (['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_deliveries', 'hook_outbox'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($secret, (string) json_encode($row), "No row of {$table} holds the secret.");
            }
        }
        $this->assertNotSame([], $log->entries());
        $this->assertStringNotContainsString($secret, (string) json_encode($log->entries()), 'No log line holds the secret.');
    }

    public function test_the_signing_secrets_are_counted_for_encrypting_again_under_a_new_key(): void
    {
        $stores = [];
        foreach ($this->app->make(ReencryptableStores::class)->all() as $store) {
            $stores[$store->name()] = $store;
        }
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $this->assertArrayHasKey('Outgoing webhook signing secrets', $stores);
        $this->assertSame('Settings', array_key_first($stores));
        $this->assertSame([], $stores['Outgoing webhook signing secrets']->underOldKeys(), 'A secret made now is under the current keys.');
    }

    public function test_an_address_the_server_may_not_call_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $this->resolver->point('inside.example.org', ['192.0.2.1']);
        $this->resolver->point('mixed.example.org', ['93.184.215.14', 'fe80::1']);
        $before = DB::table('webhook_subscriptions')->count();

        foreach (['http://listener.example.org/hooks', 'https://127.0.0.1/hooks', 'https://[::1]/hooks', 'https://inside.example.org/hooks', 'https://mixed.example.org/hooks', 'https://nowhere.example.org/hooks', 'https://user:password@listener.example.org/hooks'] as $address) {
            $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $address, 'hooks' => ['person.created']], $as)
                ->assertStatus(422)->assertJsonPath('error.code', 'addressRefused')->assertJsonStructure(['error' => ['fields' => ['address']]]);
        }

        $this->assertSame($before, DB::table('webhook_subscriptions')->count());
    }

    public function test_carrying_personal_data_needs_the_permission_to_export_it(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $body = ['address' => $this->listener, 'hooks' => ['membership.lapsed'], 'carriesPersonalData' => true];

        $this->callOperation('POST', '/api/v1/webhookSubscriptions', $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->permissions->hold($adminId, Permission::ReportsReportRunExportPersonalData);
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', $body, $as)->assertStatus(201)->assertJsonPath('webhookSubscription.carriesPersonalData', true);
    }

    public function test_an_undeclared_input_field_and_an_unknown_hook_are_refused(): void
    {
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);

        $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['person.created'], 'secret' => 'mine'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['secret']]]);
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => ['person.deleted']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['hooks.0']]]);
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', ['address' => $this->listener, 'hooks' => []], $as)->assertStatus(400);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        $body = ['address' => $this->listener, 'hooks' => ['person.created']];
        [, $plain] = $this->person();
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $keyId = $this->ids->next();
        $this->callers->accept('key-'.$keyId->value, new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
        $this->permissions->hold($keyId, Permission::SystemWebhookSubscriptionManage);

        $this->callOperation('POST', '/api/v1/webhookSubscriptions', $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', $body, $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', $body, ['Authorization' => 'Bearer key-'.$keyId->value])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/webhookSubscriptions', $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }
}
