<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Hooks\WebhookSignature;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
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
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        $secretBefore = DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret');

        $response = $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended', 'role.granted']], $as);

        $response->assertStatus(200)->assertJsonPath('webhookSubscription.hooks', ['role.ended', 'role.granted'])
            ->assertJsonPath('webhookSubscription.address', $this->listener)->assertJsonPath('webhookSubscription.carriesPersonalData', false);
        $this->assertArrayNotHasKey('signingSecret', (array) $response->json(), 'No new secret without a new address.');
        $this->assertSame($secretBefore, DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret'));
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'webhookSubscription')->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['address' => $this->listener], $as)->assertStatus(200)->assertJsonMissingPath('signingSecret');
        $this->assertSame($secretBefore, DB::table('webhook_subscriptions')->where('public_id', $id)->value('encrypted_signing_secret'), 'The same address is no change of address.');
    }

    public function test_a_new_address_gets_a_new_signing_secret_shown_once_and_deliveries_are_signed_with_it_alone(): void
    {
        $calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $calls);
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit, Permission::SystemWebhookSubscriptionView]);
        [$id, $oldSecret] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $response = $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['address' => $this->otherListener], $as);

        $response->assertStatus(200)->assertJsonPath('webhookSubscription.address', $this->otherListener);
        $newSecret = $response->json('signingSecret');
        $this->assertIsString($newSecret);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $newSecret);
        $this->assertNotSame($oldSecret, $newSecret);
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'webhookSubscription')->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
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
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        $this->resolver->point('inside.example.org', ['192.0.2.1']);

        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['address' => 'https://inside.example.org/'], $as)->assertStatus(422)->assertJsonPath('error.code', 'addressRefused');
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['carriesPersonalData' => true], $as)->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->assertSame([$this->listener, false], [DB::table('webhook_subscriptions')->where('public_id', $id)->value('address'), DB::table('webhook_subscriptions')->where('public_id', $id)->value('carries_personal_data')]);

        [$carryingId] = $this->subscribe($adminId, $as, [HookName::RoleGranted], true);
        [$otherId, $other] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $this->permissions->reach($otherId, $carryingId);
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$carryingId, ['address' => $this->otherListener], $other)
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
    }

    public function test_an_empty_change_and_an_undeclared_field_are_refused(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, [], $as)->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['signingSecret' => 'mine'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signingSecret']]]);
    }

    public function test_each_change_is_announced_and_says_when_personal_data_goes_to_a_new_address(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $this->permissions->hold($adminId, Permission::ReportsReportRunExportPersonalData);
        [$plain] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        [$carrying] = $this->subscribe($adminId, $as, [HookName::RoleGranted], true);

        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$plain, ['hooks' => ['role.ended']], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$plain, ['hooks' => ['role.ended']], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$plain, ['carriesPersonalData' => true], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$carrying, ['hooks' => ['role.ended']], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$carrying, ['address' => $this->otherListener], $as)->assertStatus(200);

        $announced = array_map(static fn (object $row): array => [
            json_decode((string) $row->ids, true)['webhookSubscriptionId'],
            json_decode((string) $row->facts, true),
            json_decode((string) $row->changed_fields, true),
            $row->caused_by_person,
        ], DB::table('hook_outbox')->where('name', HookName::WebhookSubscriptionChanged->value)
            ->whereIn('ids->webhookSubscriptionId', [$plain, $carrying])->orderBy('id')->get()->all());
        $facts = static fn (bool $added, bool $carries, bool $toNewAddress): array => ['added' => $added, 'removed' => false, 'carriesPersonalData' => $carries, 'personalDataToNewAddress' => $toNewAddress];
        $this->assertSame([
            [$plain, $facts(true, false, false), [], $adminId->value],
            [$carrying, $facts(true, true, true), [], $adminId->value],
            [$plain, $facts(false, false, false), ['hooks'], $adminId->value],
            [$plain, $facts(false, true, true), ['carriesPersonalData'], $adminId->value],
            [$carrying, $facts(false, true, false), ['hooks'], $adminId->value],
            [$carrying, $facts(false, true, true), ['address'], $adminId->value],
        ], $announced, 'A change that changes nothing is not announced, and only personal data sent where it did not go before is marked.');
    }

    public function test_a_change_works_out_what_changed_from_the_row_as_it_stands_under_its_lock(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $this->permissions->hold($adminId, Permission::ReportsReportRunExportPersonalData);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        $subscriptions = $this->app->make(WebhookSubscriptions::class);
        $readBefore = $subscriptions->find($id);
        $this->assertNotNull($readBefore);
        // Another request marks it as carrying personal data after this one read it.
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['carriesPersonalData' => true], $as)->assertStatus(200);

        $address = $this->otherListener;
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($subscriptions, $readBefore, $address): bool {
            DB::transaction(static fn (): mixed => $subscriptions->change($readBefore, $address, null, null, true));

            return true;
        });

        $last = DB::table('hook_outbox')->where('name', HookName::WebhookSubscriptionChanged->value)->where('ids->webhookSubscriptionId', $id)->orderByDesc('id')->first();
        $this->assertNotNull($last);
        $this->assertTrue(json_decode((string) $last->facts, true)['personalDataToNewAddress'], 'The board is told of the new address personal data now goes to.');
        $this->assertSame(['address'], json_decode((string) $last->changed_fields, true));
    }

    public function test_whether_the_caller_needs_the_export_permission_is_asked_of_the_row_under_its_lock(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        $this->permissions->hold($adminId, Permission::ReportsReportRunExportPersonalData);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        $subscriptions = $this->app->make(WebhookSubscriptions::class);
        $readBefore = $subscriptions->find($id);
        $this->assertNotNull($readBefore);
        // Another request marks it as carrying personal data after this one read it without that mark.
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['carriesPersonalData' => true], $as)->assertStatus(200);

        $address = $this->otherListener;
        $changed = null;
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($subscriptions, $readBefore, $address, &$changed): bool {
            $changed = DB::transaction(static fn (): mixed => $subscriptions->change($readBefore, $address, null, null, false));

            return true;
        });

        $this->assertInstanceOf(Refusal::class, $changed);
        $this->assertSame(RefusalCode::ExportPermissionNeeded, $changed->code);
        $this->assertSame($this->listener, DB::table('webhook_subscriptions')->where('public_id', $id)->value('address'), 'Personal data still goes where it went.');
    }

    public function test_a_subscription_the_caller_does_not_reach_is_refused_as_none(): void
    {
        [$otherId, $other] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($otherId, $other, [HookName::RoleGranted]);
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);

        $notTheirs = $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']], $as)->assertStatus(403);
        $missing = $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$this->ids->next()->value, ['hooks' => ['role.ended']], $as)->assertStatus(403);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
        $this->assertSame(['role.granted'], json_decode((string) DB::table('webhook_subscriptions')->where('public_id', $id)->value('hooks'), true));
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);

        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']])->assertStatus(401);
        $this->reauthentications->given = false;
        $this->callOperationFromRead('PATCH', '/api/v1/webhookSubscriptions/'.$id, ['hooks' => ['role.ended']], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }
}
