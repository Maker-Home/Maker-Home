<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Models\Closures\Closure;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Services\Hooks\HookOutbox;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key declares and lifts a closure (docs/design.md EVT-27, API-22, AUD-1): a key given the
 * permission declares one and lifts it, and the closure names the key and no person, with the key as its
 * audit entry's actor. A repeat of the same press declares and lifts once. The key is given only to a
 * reader who may see integration keys. A key without the permission is refused. A person's act names the
 * person, and so does one by a personal token and one by the frontend's key beside a person's token. Each
 * class the key's closure cancels is canceled and refunded in the key's name, once for each registration.
 * Until the migration that keeps the key has run, a key is refused and a person's act is taken.
 */
final class KeyClosureTest extends ClosuresTestCase
{
    use KeyActs;

    public function test_a_key_declares_and_lifts_a_closure_once_each_in_its_own_name(): void
    {
        $this->freezeTime();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::EventsClosureView, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $headers = KeysAlone::headers($made);
        $body = $this->closureBody();

        $first = $this->declareClosure($body, $headers)->assertStatus(201);
        $second = $this->declareClosure($body, $headers)->assertStatus(201);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $closure = $this->closureOf($first);
        $this->assertSame(1, $this->stored(Closure::class)->where('declared_by_integration_key_id', $made->key->id)->count(), 'One closure.');
        $this->assertSame([null, $made->key->id], [$closure->declared_by_person_id, $closure->declared_by_integration_key_id]);
        $this->assertActorIsTheKey($closure->public_id, $made);
        $lifting = KeysAlone::headers($made);
        $this->lift($closure->public_id, $lifting)->assertStatus(200)->assertJsonPath('state', 'lifted');
        $this->lift($closure->public_id, $lifting)->assertStatus(200);
        $lifted = $this->stored(Closure::class)->whereKey($closure->id)->sole();
        $this->assertSame([null, $made->key->id], [$lifted->lifted_by_person_id, $lifted->lifted_by_integration_key_id]);
        $this->assertSame(1, $this->closureHooks(HookName::ClosureLifted, $closure->public_id), 'Lifted once.');
        $this->assertActorIsTheKey($closure->public_id, $made);
        $person = $this->people->person();
        KeyColumnChecks::assertHeld($this, $this->app, 'closures', $closure->id, 'declared', $person->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'closures', $closure->id, 'lifted', $person->id);
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $this->freezeTime();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $closure = $this->closureOf($this->declareClosure($this->closureBody(), KeysAlone::headers($made))->assertStatus(201));
        $this->lift($closure->public_id, KeysAlone::headers($made))->assertStatus(200);
        [, $seeing] = $this->signedIn([Permission::EventsClosureView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::EventsClosureView]);

        $this->callOperation('GET', '/api/v1/closures/'.$closure->public_id, headers: $seeing)->assertStatus(200)
            ->assertJsonPath('declaredByIntegrationKey.id', $made->key->public_id)->assertJsonPath('liftedByIntegrationKey.id', $made->key->public_id)->assertJsonMissingPath('declaredBy');
        $this->callOperation('GET', '/api/v1/closures/'.$closure->public_id, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('declaredByIntegrationKey.id', $made->key->public_id)->assertJsonPath('liftedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_closure_names_the_person(): void
    {
        $this->freezeTime();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsClosureView]);
        [$admin, $as] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $before = $this->stored(Closure::class)->count();

        $this->declareClosure($this->closureBody(), KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($before, $this->stored(Closure::class)->count(), 'Nothing is declared.');
        $closure = $this->closureOf($this->declareClosure($this->closureBody(), [...$as, 'Idempotency-Key' => 'person-'.bin2hex(random_bytes(6))])->assertStatus(201));
        $this->lift($closure->public_id, [...$as, 'Idempotency-Key' => 'person-'.bin2hex(random_bytes(6))])->assertStatus(200);

        $stored = $this->stored(Closure::class)->whereKey($closure->id)->sole();
        $this->assertSame([$admin->id, null, $admin->id, null], [$stored->declared_by_person_id, $stored->declared_by_integration_key_id, $stored->lifted_by_person_id, $stored->lifted_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [$holder, $token] = $this->signedInWithPersonalToken([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend], $this->personWithFactor());
        [$beside, $as] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);

        $byToken = $this->closureOf($this->declareClosure($this->closureBody(), [...$token, 'Idempotency-Key' => 'token-'.bin2hex(random_bytes(6))])->assertStatus(201));
        $byFrontend = $this->closureOf($this->declareClosure($this->closureBody(), [...$this->besideFrontendKey($as), 'Idempotency-Key' => 'frontend-'.bin2hex(random_bytes(6))])->assertStatus(201));

        $this->assertSame([$holder->id, null], [$byToken->declared_by_person_id, $byToken->declared_by_integration_key_id]);
        $this->assertSame([$beside->id, null], [$byFrontend->declared_by_person_id, $byFrontend->declared_by_integration_key_id]);
    }

    public function test_a_class_a_keys_closure_cancels_is_refunded_once_for_each_registration_in_the_keys_name(): void
    {
        $this->freezeTime();
        $event = $this->membersClass(seats: 4, price: 2500, days: 3);
        $first = $this->member();
        $second = $this->member();
        $registrations = [$this->registrations->registered($event, $first)->registrations[0], $this->registrations->registered($event, $second)->registrations[0]];
        $this->work();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);

        $this->declareClosure($this->closureBody([[$event, 'cancel']]), KeysAlone::headers($made))->assertStatus(201);
        $this->cancelRegistrationsOf($event->public_id, $made->key->public_id);

        foreach ($registrations as $registration) {
            $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
            $this->assertSame([null, $made->key->id], [$stored->canceled_by_person_id, $stored->canceled_by_integration_key_id]);
            $orders = $this->stored(RefundOrder::class)->where('person_id', $stored->person_id)->get()->all();
            $this->assertCount(1, $orders, 'One refund for each registration.');
            $this->assertSame([2500, null, $made->key->id], [$orders[0]->amount, $orders[0]->ordered_by_person_id, $orders[0]->ordered_by_integration_key_id]);
        }
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_closure_is_taken(): void
    {
        $this->freezeTime();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        [$admin, $as] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);

        $byKeys = DB::table('closures')->whereNull('declared_by_person_id')->count();
        $this->whileColumnPending('closures', 'declared_by_integration_key_id', function () use ($made, $as, $admin, $byKeys): void {
            $this->declareClosure($this->closureBody(), KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't declare closures with an integration key until the update finishes.");
            $closure = $this->closureOf($this->declareClosure($this->closureBody(), [...$as, 'Idempotency-Key' => 'person-'.bin2hex(random_bytes(6))])->assertStatus(201));
            $this->assertSame($admin->id, $closure->declared_by_person_id);
            $this->assertSame($byKeys, DB::table('closures')->whereNull('declared_by_person_id')->count(), 'The key declared nothing.');
        });
    }

    /**
     * Run the registrations part's listener on the cancel hook of an event, read from the outbox, as a
     * worker does, and check that it names the key.
     *
     * @param  string  $eventId  The event's public id.
     * @param  string  $keyId  The key's public id the hook names.
     */
    private function cancelRegistrationsOf(string $eventId, string $keyId): void
    {
        $row = DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$eventId])->sole();
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $row->public_id));
        $this->assertIsArray($found);
        $this->assertSame([null, $keyId], [$found['hook']->causedByPersonId, $found['hook']->causedByIntegrationKeyId]);
        $listener = $this->app->make(CancelRegistrationsOfCanceledEvent::class);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), static function () use ($listener, $found): bool {
            $listener->handle($found['hook']);
            $listener->handle($found['hook']);

            return true;
        });
    }
}
