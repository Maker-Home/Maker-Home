<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Services\Hooks\WebhookSigningSecrets;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;

/**
 * The operation removeWebhookSubscription (docs/design.md INT-8): a subscription ends now, audited and
 * announced, and nothing more is delivered to its address.
 */
final class RemoveWebhookSubscriptionTest extends HooksTestCase
{
    public function test_a_removed_subscription_is_audited_is_refused_after_and_cannot_be_removed_twice(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $response = $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $as);

        $response->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertNotNull(DB::table('webhook_subscriptions')->where('public_id', $id)->value('removed_at'));
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'webhookSubscription')->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $removal = DB::table('hook_outbox')->where('name', HookName::WebhookSubscriptionChanged->value)->where('ids->webhookSubscriptionId', $id)->orderByDesc('id')->first();
        $this->assertNotNull($removal);
        $this->assertSame(['added' => false, 'removed' => true, 'carriesPersonalData' => false, 'personalDataToNewAddress' => false], json_decode((string) $removal->facts, true), 'The removal is announced.');
        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(403);
        $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $this->assertSame(0, DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $id))->count());
    }

    public function test_removing_a_subscription_erases_its_signing_secret_in_the_same_change(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        $this->assertNotNull(DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret'));

        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(204);

        $this->assertNull(DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret'));
        $entry = DB::table('audit_entries')->where('record_type', 'webhookSubscription')->where('record_public_id', $id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertStringContainsString('"field": "encryptedSigningSecret", "auditClass": "secret"}', (string) $entry->changes, 'The trail says the secret changed, and not what it was.');
        $named = array_map(static fn (StoredSecret $secret): string => $secret->id, $this->app->make(WebhookSigningSecrets::class)->underOldKeys());
        $this->assertNotContains($id, $named, 'Nothing is left to encrypt again.');
    }

    public function test_a_subscription_the_caller_does_not_reach_is_refused_as_none_and_stays(): void
    {
        [$otherId, $other] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($otherId, $other, [HookName::RoleGranted]);
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);

        $notTheirs = $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(403);
        $missing = $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$this->ids->next()->value, headers: $as)->assertStatus(403);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
        $this->assertNull(DB::table('webhook_subscriptions')->where('public_id', $id)->value('removed_at'));
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id.'?reason=done', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        [$plainId, $plain] = $this->person();
        $this->permissions->reach($plainId, $id);

        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id)->assertStatus(401);
        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }
}
