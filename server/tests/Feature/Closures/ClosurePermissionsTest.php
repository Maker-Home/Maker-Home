<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Closures\Closure;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** Who may declare a closure, lift one and read them (EVT-27, PRM-12, SEC-2). */
final class ClosurePermissionsTest extends ClosuresTestCase
{
    public function test_a_role_holding_the_declaring_and_the_lifting_declares_and_lifts_with_a_fresh_reauthentication(): void
    {
        $session = $this->aClass(3);
        [$admin, $as] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);

        $declared = $this->answered($this->declareClosure($this->closureBody([[$session, 'cancel']]), $as), 201, 'declaring')
            ->assertJsonPath('state', 'declared')->assertJsonPath('declaredBy.id', $admin->public_id)->assertJsonPath('reason', 'A storm is coming.');
        $this->assertStringContainsString('no-store', (string) $declared->headers->get('Cache-Control'));
        $this->assertNotNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
        $id = (string) $declared->json('id');

        $this->answered($this->lift($id, $as), 200, 'lifting')->assertJsonPath('state', 'lifted')->assertJsonPath('liftedBy.id', $admin->public_id);
        $this->assertSame($admin->id, $this->stored(Closure::class)->where('public_id', $id)->sole()->lifted_by_person_id);
    }

    public function test_without_a_fresh_reauthentication_nothing_is_declared_or_lifted(): void
    {
        $session = $this->aClass(3);
        $as = $this->boardAdmin();
        $id = (string) $this->declareClosure($this->closureBody(), $as)->assertStatus(201)->json('id');
        $before = $this->stored(Closure::class)->count();
        $this->reauthentications->given = false;

        $this->answered($this->declareClosure($this->closureBody([[$session, 'cancel']]), $as), 403, 'declaring')->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->answered($this->lift($id, $as), 403, 'lifting')->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame($before, $this->stored(Closure::class)->count());
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
        $this->assertNull($this->stored(Closure::class)->where('public_id', $id)->sole()->lifted_at);
    }

    public function test_a_role_holding_the_reading_or_every_other_permission_of_events_reads_closures_and_declares_and_lifts_nothing(): void
    {
        $session = $this->aClass(3);
        $id = (string) $this->declareClosure($this->closureBody(), $this->boardAdmin())->assertStatus(201)->json('id');
        [, $viewer] = $this->signedIn([Permission::EventsClosureView]);
        [, $editor] = $this->signedIn(self::everyPermissionOf([Area::Events], [Permission::EventsClosureCreate, Permission::EventsClosureLift]));

        foreach (['the reading alone' => $viewer, 'every other permission of events' => $editor] as $who => $as) {
            $this->answered($this->callOperation('GET', '/api/v1/closures/'.$id, headers: $as), 200, $who.' reading')->assertJsonPath('id', $id);
            $this->answered($this->callOperation('GET', '/api/v1/closures?limit=200', headers: $as), 200, $who.' listing');
            $this->answered($this->declareClosure($this->closureBody([[$session, 'cancel']]), $as), 403, $who.' declaring')->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($this->lift($id, $as), 403, $who.' lifting')->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
        $this->assertNull($this->stored(Closure::class)->where('public_id', $id)->sole()->lifted_at);
    }

    public function test_a_person_with_no_role_reads_nothing_and_a_personal_token_is_shut_out(): void
    {
        $id = (string) $this->declareClosure($this->closureBody(), $this->boardAdmin())->assertStatus(201)->json('id');
        [, $plain] = $this->signedIn(person: $this->member(null));

        $this->answered($this->callOperation('GET', '/api/v1/closures', headers: $plain), 403, 'a member listing')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->callOperation('GET', '/api/v1/closures/'.$id, headers: $plain), 403, 'a member reading');
        $this->answered($this->declareClosure($this->closureBody(), $plain), 403, 'a member declaring');
    }

    public function test_a_key_does_what_its_permissions_allow_reading_declaring_and_lifting_a_closure(): void
    {
        $session = $this->aClass(3);
        $id = (string) $this->declareClosure($this->closureBody(), $this->boardAdmin())->assertStatus(201)->json('id');
        $reading = [Permission::EventsClosureView, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish];
        $declaring = [Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete];
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, ...$declaring, ...$reading]);
        $readingKey = ['MH-Integration-Key' => (string) $this->answered($this->makeKey($admin, $reading), 201, 'a key given the reading')->json('key')];
        $declaringKey = ['MH-Integration-Key' => (string) $this->answered($this->makeKey($admin, [...$reading, ...$declaring]), 201, 'a key given the declaring')->json('key')];

        $this->answered($this->callOperation('GET', '/api/v1/closures/'.$id, headers: $readingKey), 200, 'a key reading')->assertJsonPath('id', $id);
        $this->answered($this->declareClosure($this->closureBody([[$session, 'cancel']]), $readingKey), 403, 'a key without the permission declaring')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->lift($id, $readingKey), 403, 'a key without the permission lifting')->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);

        $declared = (string) $this->answered($this->declareClosure($this->closureBody([[$session, 'cancel']]), $declaringKey), 201, 'a key with the permission declaring')->json('id');
        $this->assertNotNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
        $this->answered($this->lift($declared, $declaringKey), 200, 'a key with the permission lifting');
        $this->assertSame(1, $this->closureHooks(HookName::ClosureLifted, $declared));
    }

    public function test_an_id_that_names_no_closure_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::EventsClosureView, Permission::EventsClosureLift, Permission::MessagesBroadcastSend]);

        $this->answered($this->callOperation('GET', '/api/v1/closures/'.$this->unknownId()->value, headers: $as), 404, 'reading')->assertJsonPath('error.code', 'notFound');
        $this->answered($this->lift($this->unknownId()->value, $as), 404, 'lifting')->assertJsonPath('error.code', 'notFound');
    }

    /**
     * Make an integration key holding some permissions.
     *
     * @param  array<string, string>  $admin  The headers of an admin who makes keys.
     * @param  list<Permission>  $permissions  What it holds.
     * @return TestResponse<Response>
     */
    private function makeKey(array $admin, array $permissions): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin);
    }
}
