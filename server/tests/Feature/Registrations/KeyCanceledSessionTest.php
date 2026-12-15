<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Hooks\HookOutbox;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A class an integration key cancels (docs/design.md EVT-8, PAY-10, API-22): a key given the permission to
 * manage events cancels a class, and each of its registrations is canceled and given back what was paid in
 * the key's name, one refund for each, however often the hook comes, even where the key was revoked before
 * the registrations part's listener ran, since revoking undoes nothing.
 */
final class KeyCanceledSessionTest extends RegistrationsTestCase
{
    use KeyActs;

    public function test_a_class_a_key_cancels_refunds_each_registration_once_in_the_keys_name_after_the_key_is_revoked(): void
    {
        $this->freezeTime();
        $session = $this->membersClass(seats: 3, price: 2500);
        $people = [$this->member(), $this->member()];
        $registrations = array_map(fn (Person $person): Registration => $this->registrations->registered($session, $person)->registrations[0], $people);
        $this->work();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/cancel', ['reason' => 'The room is flooded.'], KeysAlone::headers($made))->assertStatus(200);
        DB::transaction(function () use ($made): void {
            $this->app->make(IntegrationKeyService::class)->revoke($made->key);
        });
        $row = DB::table('hook_outbox')->where('name', HookName::SessionCanceled->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->sole();
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $row->public_id));
        $this->assertIsArray($found);
        $this->assertSame([null, $made->key->public_id], [$found['hook']->causedByPersonId, $found['hook']->causedByIntegrationKeyId]);
        $listener = $this->app->make(CancelRegistrationsOfCanceledSession::class);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), static function () use ($listener, $found): bool {
            $listener->handle($found['hook']);
            $listener->handle($found['hook']);

            return true;
        });

        foreach ($registrations as $registration) {
            $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
            $this->assertSame([null, $made->key->id], [$stored->canceled_by_person_id, $stored->canceled_by_integration_key_id]);
            $orders = $this->stored(RefundOrder::class)->where('person_id', $stored->person_id)->get()->all();
            $this->assertCount(1, $orders, 'One refund for each registration.');
            $this->assertSame([2500, null, $made->key->id, null, $made->key->id], [$orders[0]->amount, $orders[0]->ordered_by_person_id, $orders[0]->ordered_by_integration_key_id, $orders[0]->confirmed_by_person_id, $orders[0]->confirmed_by_integration_key_id]);
        }
    }
}
