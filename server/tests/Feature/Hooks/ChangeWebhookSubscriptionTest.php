<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Support\Hooks\WebhookSignature;
use Illuminate\Support\Facades\DB;
use Tests\Support\Hooks\FakeOutboundHttp;

/**
 * The operation changeWebhookSubscription (docs/design.md INT-8, SEC-65): only the fields sent change,
 * audited, and the signing secret stays; a new address is checked, and a subscription that will carry
 * personal data needs the permission to export it.
 */
final class ChangeWebhookSubscriptionTest extends HooksTestCase
{
    public function test_only_the_fields_sent_change_and_the_change_is_audited(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        $secretBefore = DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret');

        $response = $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended', 'role.granted']], $as);

        $response->assertStatus(200)->assertJsonPath('webhookSubscription.hooks', ['role.ended', 'role.granted'])
            ->assertJsonPath('webhookSubscription.address', $this->listener)->assertJsonPath('webhookSubscription.carriesPersonalData', false);
        $this->assertArrayNotHasKey('signingSecret', (array) $response->json(), 'No new secret without a new address.');
        $this->assertSame($secretBefore, DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret'));
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_kind', 'webhookSubscription')->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['address' => $this->listener], $as)->assertStatus(200)->assertJsonMissingPath('signingSecret');
        $this->assertSame($secretBefore, DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret'), 'The same address is no change of address.');
    }

    public function test_a_new_address_gets_a_new_signing_secret_shown_once_and_deliveries_are_signed_with_it_alone(): void
    {
        $calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $calls);
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage, Permission::SystemWebhookSubscriptionView]);
        [$id, $oldSecret] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $response = $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['address' => $this->otherListener], $as);

        $response->assertStatus(200)->assertJsonPath('webhookSubscription.address', $this->otherListener);
        $newSecret = $response->json('signingSecret');
        $this->assertIsString($newSecret);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $newSecret);
        $this->assertNotSame($oldSecret, $newSecret);
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_kind', 'webhookSubscription')->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $this->assertStringNotContainsString($newSecret, (string) DB::table('audit_entries')->where('record_public_id', $id)->get()->toJson(), 'The trail never holds the secret.');
        $this->assertArrayNotHasKey('signingSecret', (array) $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(200)->json(), 'Shown this once.');
        $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $call = $calls->callsTo($this->otherListener)[0] ?? null;
        $this->assertNotNull($call);
        $timestamp = $call['headers'][WebhookSignature::TIMESTAMP_HEADER];
        $signature = $call['headers'][WebhookSignature::SIGNATURE_HEADER];
        $this->assertTrue(WebhookSignature::verify($newSecret, $timestamp, $call['body'], $signature));
        $this->assertFalse(WebhookSignature::verify($oldSecret, $timestamp, $call['body'], $signature), 'Whoever held the old secret cannot sign for the new address.');
    }

    public function test_a_new_address_the_server_may_not_call_and_personal_data_without_the_permission_are_refused(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        $this->resolver->point('inside.example.org', ['192.0.2.1']);

        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['address' => 'https://inside.example.org/'], $as)->assertStatus(422)->assertJsonPath('error.code', 'addressRefused');
        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['carriesPersonalData' => true], $as)->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->assertSame([$this->listener, false], [DB::table('webhook_subscriptions')->where('public_id', $id)->value('address'), DB::table('webhook_subscriptions')->where('public_id', $id)->value('carries_personal_data')]);

        [$carryingId] = $this->subscribe($adminId, $as, [HookName::RoleGranted], true);
        [$otherId, $other] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        $this->permissions->reach($otherId, $carryingId);
        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$carryingId, ['address' => $this->otherListener], $other)
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
    }

    public function test_an_empty_change_and_an_undeclared_field_are_refused(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, [], $as)->assertStatus(400);
        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['signingSecret' => 'mine'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signingSecret']]]);
    }

    public function test_a_subscription_the_caller_does_not_reach_is_not_found(): void
    {
        [$otherId, $other] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($otherId, $other, [HookName::RoleGranted]);
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);

        $notTheirs = $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']], $as)->assertStatus(404);
        $missing = $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$this->ids->next()->value, ['hooks' => ['role.ended']], $as)->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
        $this->assertSame(['role.granted'], json_decode((string) DB::table('webhook_subscriptions')->where('public_id', $id)->value('hooks'), true));
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        [$personalId, $personal] = $this->person([Permission::SystemWebhookSubscriptionManage], TokenScope::PersonalToken);
        $this->permissions->reach($personalId, $id);

        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']])->assertStatus(401);
        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']], $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->proofs->given = false;
        $this->callOperation('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']], $as)->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
    }
}
