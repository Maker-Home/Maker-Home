<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\PermissionRoute;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Permissions\RoutePermission;
use App\Support\PublicId;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\EveryRecordPermissionAnswer;
use Tests\Support\Api\RecordingRefusedPermissions;
use Tests\Support\Api\ScriptedPermissionAnswer;
use Tests\Support\Permissions\FormSamples;

/**
 * The permission middleware asks the key a route's form works out (docs/design.md API-10, PRM-8, PRM-11, SEC-28),
 * as it asks a key named on the route: a caller who holds it passes, one who does not is refused for it, named,
 * and the refusal is counted; a call with no credential is refused for it; and a worked-out key that is no case
 * of the catalogue is held by nobody. Each form writes the string its route's list holds.
 */
final class PermissionFormsTest extends TestCase
{
    private ScriptedPermissionAnswer $permissions;

    private RecordingRefusedPermissions $refusals;

    private Router $router;

    private PublicId $person;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->permissions = new ScriptedPermissionAnswer;
        $this->refusals = new RecordingRefusedPermissions;
        $this->router = FormSamples::router();
        $this->person = PublicId::fromBits(str_repeat("\1", 16));
    }

    public function test_by_path_on_a_read_a_create_and_a_custom_method_asks_the_key_the_rule_gives_and_passes_its_holder(): void
    {
        $read = FormSamples::add($this->router, 'GET', '/tools', 'Tools\\ListTools', [CheckPermission::byPath()]);
        $create = FormSamples::add($this->router, 'POST', '/people', 'People\\CreatePerson', [CheckPermission::byPath()]);
        $replay = FormSamples::add($this->router, 'POST', '/webhookDeliveries/{webhookDeliveryId}/replay', 'Hooks\\ReplayWebhookDelivery', [CheckPermission::byPath()]);

        foreach ([[$read, Permission::AccessToolView], [$create, Permission::MembersPersonCreate], [$replay, Permission::SystemWebhookDeliveryReplay]] as [$route, $permission]) {
            $this->assertPermissionMissing($permission->value, $this->call($route), 'A caller who does not hold it is refused for it.');
            $this->permissions->hold($this->person, $permission);
            $this->assertSame(200, $this->call($route)->getStatusCode(), 'A caller who holds it passes.');
        }
        $this->assertCount(3, $this->refusals->counted, 'Each refusal is counted.');
    }

    public function test_by_path_on_a_change_and_a_removal_asks_the_methods_action_which_nobody_holds_today(): void
    {
        $this->permissions->hold($this->person, Permission::AccessToolManage);
        $change = FormSamples::add($this->router, 'PATCH', '/tools/{toolId}', 'Tools\\ChangeTool', [CheckPermission::byPath()]);
        $remove = FormSamples::add($this->router, 'DELETE', '/tools/{toolId}', 'Tools\\RetireTool', [CheckPermission::byPath()]);

        $this->assertPermissionMissing('access.tool.edit', $this->call($change), 'A worked-out key that is no case of the catalogue is refused, named.');
        $this->assertPermissionMissing('access.tool.delete', $this->call($remove));
        $this->assertCount(2, $this->refusals->counted);
    }

    public function test_by_path_with_a_resource_asks_that_resource_with_the_methods_action_or_the_verb(): void
    {
        $text = FormSamples::add($this->router, 'PATCH', '/events/{eventId}/text', 'Events\\ChangeEventText', [CheckPermission::byPath(resource: 'eventText')]);
        $replay = FormSamples::add($this->router, 'POST', '/hooks/{hookId}/replay', 'Hooks\\ReplayHook', [CheckPermission::byPath(resource: 'webhookDelivery')]);

        $this->assertPermissionMissing('events.eventText.edit', 'events.eventText.mine.edit', $this->call($text));
        $this->assertPermissionMissing('system.webhookDelivery.replay', $this->call($replay));
        $this->permissions->hold($this->person, Permission::EventsEventTextEdit, Permission::EventsEventTextMineEdit);
        $this->permissions->hold($this->person, Permission::SystemWebhookDeliveryReplay);
        $this->assertSame(200, $this->call($text)->getStatusCode());
        $this->assertSame(200, $this->call($replay)->getStatusCode());
    }

    public function test_part_of_asks_the_records_view_on_a_get_and_its_edit_on_a_put_and_a_delete(): void
    {
        $read = FormSamples::add($this->router, 'GET', '/tools/{toolId}/hours', 'Tools\\ReadToolHours', [CheckPermission::partOf('tool')]);
        $set = FormSamples::add($this->router, 'PUT', '/tools/{toolId}/hours', 'Tools\\SetToolHours', [CheckPermission::partOf('tool')]);
        $clear = FormSamples::add($this->router, 'DELETE', '/tools/{toolId}/hours', 'Tools\\ClearToolHours', [CheckPermission::partOf('tool')]);

        $this->assertPermissionMissing('access.tool.view', $this->call($read));
        $this->permissions->hold($this->person, Permission::AccessToolView);
        $this->assertSame(200, $this->call($read)->getStatusCode());
        $this->assertPermissionMissing('access.tool.edit', $this->call($set));
        $this->assertPermissionMissing('access.tool.edit', $this->call($clear));
    }

    public function test_a_preview_asks_what_the_operation_it_names_asks(): void
    {
        FormSamples::add($this->router, 'POST', '/people', 'People\\CreatePerson', [CheckPermission::byPath()]);
        $preview = FormSamples::add($this->router, 'GET', '/people/creationPreview', 'People\\PreviewPersonCreation', [CheckPermission::preview('createPerson')]);

        $this->assertPermissionMissing('members.person.create', $this->call($preview));
        $this->permissions->hold($this->person, Permission::MembersPersonCreate);
        $this->assertSame(200, $this->call($preview)->getStatusCode());
    }

    public function test_all_permissions_asks_the_global_admin(): void
    {
        $route = FormSamples::add($this->router, 'POST', '/people/{personId}/roles', 'People\\GiveRole', [CheckPermission::allPermissions()]);

        $this->assertPermissionMissing('system.globalAdmin', $this->call($route));
        $this->permissions->hold($this->person, Permission::SystemGlobalAdmin);
        $this->assertSame(200, $this->call($route)->getStatusCode());
    }

    public function test_built_in_alone_asks_the_mine_key_and_built_in_as_well_the_every_record_key(): void
    {
        $this->permissions->hold($this->person, Permission::MembersPersonView);
        $alone = FormSamples::add($this->router, 'GET', '/people/{personId}', 'People\\ReadPerson', [CheckPermission::byPath(onlyFor: [Relationship::Own])]);
        $aloneForEach = FormSamples::add($this->router, 'GET', '/events/{eventId}/people/{personId}', 'People\\ReadEventPerson', [CheckPermission::byPath(onlyForEach: ['eventId' => Relationship::Instructor, 'personId' => Relationship::Own])]);
        $also = FormSamples::add($this->router, 'GET', '/people/{personId}/x', 'People\\ReadPersonX', [CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Own, BuiltInHolder::GoodStanding], alsoForEach: ['personId' => Relationship::Guardian], inGoodStanding: true)]);

        $signedIn = FormSamples::add($this->router, 'GET', '/people/{personId}/tokens', 'People\\ListPersonTokens', [CheckPermission::byPath(onlyFor: [BuiltInHolder::SignedIn], ownRecords: true)]);
        $directory = FormSamples::add($this->router, 'GET', '/people/directory', 'People\\SearchDirectory', [CheckPermission::byPath(resource: 'websiteDirectory', onlyFor: [BuiltInHolder::GoodStanding])]);

        $this->assertPermissionMissing('members.person.mine.view', $this->call($alone), 'Built in alone, nothing a role is given answers.');
        $this->assertPermissionMissing('members.person.mine.view', $this->call($aloneForEach));
        $this->assertSame(200, $this->call($also)->getStatusCode(), 'Built in as well, the every-record key still answers.');
        $this->assertPermissionMissing('members.token.mine.view', $this->call($signedIn), 'Built in alone for any signed-in person, it asks the mine key.');
        $this->assertPermissionMissing('members.websiteDirectory.view', $this->call($directory), 'Built in alone for good standing alone, it asks the every-record key.');
    }

    public function test_today_s_marks_beside_a_form_change_nothing_at_the_call(): void
    {
        $this->permissions->hold($this->person, Permission::AccessToolView);
        $route = FormSamples::add($this->router, 'GET', '/tools', 'Tools\\ListTools', [CheckPermission::byPath(ownRecords: true, eachRecord: true, namingPerson: [VisibilityClass::Admin])]);

        $this->assertSame(200, $this->call($route)->getStatusCode());
    }

    public function test_by_role_alone_asks_whether_the_caller_holds_the_key_for_every_record(): void
    {
        $route = FormSamples::add($this->router, 'GET', '/tools', 'Tools\\ListTools', [CheckPermission::byRoleAlone(Permission::AccessToolView)]);

        $this->assertPermissionMissing('access.tool.view', $this->call($route, answers: new EveryRecordPermissionAnswer(false)), 'A caller who holds it only through a relationship is refused, named.');
        $this->assertCount(1, $this->refusals->counted, 'The refusal is counted.');
        $this->assertSame(200, $this->call($route, answers: new EveryRecordPermissionAnswer(true))->getStatusCode(), 'A caller who holds it for every record passes.');
    }

    public function test_public_asks_nothing_and_no_credential_is_refused_by_every_form(): void
    {
        $public = FormSamples::add($this->router, 'GET', '/tools', 'Tools\\ListTools', [CheckPermission::public()]);
        $this->assertSame(200, $this->call($public, Caller::nobody())->getStatusCode());

        foreach ([CheckPermission::byPath(), CheckPermission::partOf('tool'), CheckPermission::allPermissions()] as $form) {
            $route = FormSamples::add(FormSamples::router(), 'GET', '/tools/{toolId}/hours', 'Tools\\ReadToolHours', [$form]);
            $answer = $this->call($route, Caller::nobody());
            $this->assertInstanceOf(RefusalResponse::class, $answer);
            $this->assertSame('noCredential', $answer->refusal->code->value, 'A call with no credential is refused for it before any key is asked.');
        }
        $this->assertSame([], $this->refusals->counted, 'A missing credential is not a refused permission.');
    }

    public function test_each_form_is_one_call_that_writes_its_word_then_its_parts_and_reads_back(): void
    {
        $prefix = CheckPermission::class.':';
        $this->assertSame($prefix.'byPath', CheckPermission::byPath());
        $this->assertSame($prefix.'byPath,resource=eventRoster', CheckPermission::byPath(resource: 'eventRoster'));
        $this->assertSame($prefix.'partOf,record=event', CheckPermission::partOf('event'));
        $this->assertSame($prefix.'partOf,record=event,onlyFor=instructor', CheckPermission::partOf('event', onlyFor: [Relationship::Instructor]));
        $this->assertSame($prefix.'preview,operation=retireArea', CheckPermission::preview('retireArea'));
        $this->assertSame($prefix.'allPermissions', CheckPermission::allPermissions());
        $this->assertSame($prefix.'allPermissions,namingPerson=name', CheckPermission::allPermissions(namingPerson: []));
        $this->assertSame($prefix.'byPath,alsoFor=own|payer', CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer]));
        $this->assertSame($prefix.'byPath,onlyFor=own|guardian', CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::Guardian]));
        $this->assertSame($prefix.'byPath,onlyFor=goodStanding', CheckPermission::byPath(onlyFor: [BuiltInHolder::GoodStanding]));
        $this->assertSame($prefix.'byPath,alsoFor=own|signedIn', CheckPermission::byPath(alsoFor: [Relationship::Own, BuiltInHolder::SignedIn]));
        $this->assertSame($prefix.'byPath,onlyFor=', CheckPermission::byPath(onlyFor: []), 'A list given empty is written, so the walk finds it built in for nobody.');
        $this->assertSame($prefix.'byPath,alsoForEach=courseId:courseInstructor|personId:own', CheckPermission::byPath(alsoForEach: ['courseId' => Relationship::CourseInstructor, 'personId' => Relationship::Own]));
        $this->assertSame($prefix.'byPath,onlyForEach=meetingId:instructor|personId:own', CheckPermission::byPath(onlyForEach: ['meetingId' => Relationship::Instructor, 'personId' => Relationship::Own]));
        $this->assertSame($prefix.'byPath,inGoodStanding=true,ownRecords=true,eachRecord=true,namingPerson=name', CheckPermission::byPath(inGoodStanding: true, ownRecords: true, eachRecord: true, namingPerson: []));
        $this->assertSame($prefix.'byPath,namingPerson=signIn|admin', CheckPermission::byPath(namingPerson: [VisibilityClass::SignIn, VisibilityClass::Admin]));

        $read = PermissionRoute::of(CheckPermission::byPath(alsoFor: [BuiltInHolder::GoodStanding], inGoodStanding: true));
        $this->assertSame([['goodStanding'], true, false], [$read->builtInFor(), $read->heldInGoodStanding(), $read->isBuiltInAlone()], 'The string reads back as the form.');
    }

    /**
     * Call the middleware for a route as a caller, and answer what it answered.
     *
     * @param  Route  $route  The route.
     * @param  ?Caller  $caller  The caller; the sample person's token when none.
     * @param  ?PermissionAnswer  $answers  The permission function; the scripted one when none.
     */
    private function call(Route $route, ?Caller $caller = null, ?PermissionAnswer $answers = null): Response
    {
        $request = Request::create('/'.$route->uri(), $route->methods()[0]);
        $request->setRouteResolver(static fn (): Route => $route);
        ($caller ?? new Caller(CredentialType::Token, $this->person, PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::Everything]))->keepOn($request);
        $middleware = new CheckPermission($answers ?? $this->permissions, $this->refusals, new RoutePermission(FormSamples::frame(), $this->router));
        $declaration = '';
        foreach ($route->middleware() as $entry) {
            if (str_starts_with($entry, CheckPermission::class.':')) {
                $declaration = substr($entry, strlen(CheckPermission::class) + 1);
            }
        }

        return $middleware->handle($request, static fn (): Response => new Response('passed'), ...explode(',', $declaration));
    }

    /**
     * Assert an answer refuses the caller for a missing permission, named by its key.
     *
     * @param  string  $key  The key it names.
     * @param  Response  $answer  The answer.
     * @param  string  $message  What it shows.
     */
    private function assertPermissionMissing(string $key, Response $answer, string $message = ''): void
    {
        $this->assertInstanceOf(RefusalResponse::class, $answer, $message);
        $this->assertSame('permissionMissing', $answer->refusal->code->value, $message);
        $this->assertSame($key, json_decode((string) $answer->getContent(), true)['error']['permission'] ?? null, $message);
    }
}
