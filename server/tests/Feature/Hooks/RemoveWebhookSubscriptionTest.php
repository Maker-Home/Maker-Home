<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use Illuminate\Support\Facades\DB;

/**
 * The operation removeWebhookSubscription (docs/design.md INT-8): a subscription ends now, audited, and
 * nothing more is delivered to its address.
 */
final class RemoveWebhookSubscriptionTest extends HooksTestCase
{
    public function test_a_removed_subscription_is_audited_is_no_longer_found_and_cannot_be_removed_twice(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $response = $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $as);

        $response->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertNotNull(DB::table('webhook_subscriptions')->where('public_id', $id)->value('removed_at'));
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_kind', 'webhookSubscription')->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(404);
        $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $this->assertSame(0, DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $id))->count());
    }

    public function test_a_subscription_the_caller_does_not_reach_is_not_found_and_stays(): void
    {
        [$otherId, $other] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($otherId, $other, [HookName::RoleGranted]);
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);

        $notTheirs = $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(404);
        $missing = $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$this->ids->next()->value, headers: $as)->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
        $this->assertNull(DB::table('webhook_subscriptions')->where('public_id', $id)->value('removed_at'));
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$id.'?reason=done', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        [$plainId, $plain] = $this->person();
        $this->permissions->reach($plainId, $id);
        [$personalId, $personal] = $this->person([Permission::SystemWebhookSubscriptionManage], TokenScope::PersonalToken);
        $this->permissions->reach($personalId, $id);

        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$id)->assertStatus(401);
        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$id, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
