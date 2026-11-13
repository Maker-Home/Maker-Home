<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;

/**
 * The operation readWebhookSubscription (docs/design.md INT-8, SEC-10): one subscription that holds,
 * without its secret; one the caller does not reach is answered exactly as one that does not exist.
 */
final class ReadWebhookSubscriptionTest extends HooksTestCase
{
    public function test_a_subscription_is_read_without_its_secret(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage, Permission::SystemWebhookSubscriptionView]);
        [$id, $secret] = $this->subscribe($adminId, $as, [HookName::SignInNewDevice, HookName::PasswordChanged]);

        $response = $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id, headers: $as);

        $response->assertStatus(200)->assertJsonPath('id', $id)->assertJsonPath('hooks', ['signIn.newDevice', 'password.changed']);
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_subscription_the_caller_does_not_reach_or_that_was_removed_is_not_found(): void
    {
        [$otherId, $other] = $this->person([Permission::SystemWebhookSubscriptionManage, Permission::SystemWebhookSubscriptionView]);
        [$id] = $this->subscribe($otherId, $other, [HookName::RoleGranted]);
        [$removed] = $this->subscribe($otherId, $other, [HookName::RoleGranted]);
        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$removed, headers: $other)->assertStatus(204);
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionView]);

        $notTheirs = $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(404);
        $missing = $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$this->ids->next()->value, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$removed, headers: $other)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/webhookSubscriptions/notAnId', headers: $as)->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage, Permission::SystemWebhookSubscriptionView]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id.'?withSecret=true', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['withSecret']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        [$personalId, $personal] = $this->person([Permission::SystemWebhookSubscriptionView], TokenScope::PersonalToken);
        $this->permissions->reach($personalId, $id);

        $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id)->assertStatus(401);
        $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$id, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
