<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Http\Middleware\CheckPermission;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Permissions\NoKeyPermissions;
use App\Support\Permissions\PermissionFacts;
use App\Support\Permissions\RoutePermission;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\PermissionRuleWalk;
use Tests\Support\Api\RecordingRefusedPermissions;
use Tests\Support\Permissions\FormSamples;
use Tests\Support\Standards\PathRule;

/**
 * A small custom method asks a permission it shares with another operation of its record, and holds no key of its
 * own (docs/design.md API-10, PRM-11): by its path with the action named, `byPath(action: 'edit')`, or as a preview
 * of the operation it previews, built in beside that key for whom that operation is. The caller is asked that key,
 * or its mine twin where the call is built in as well, and the route walk lets such a call ask other than its
 * path's verb, while it still finds an action named that the path already reads as.
 */
final class SharedPermissionTest extends TestCase
{
    private Router $router;

    private PublicId $person;

    /** @var list<Permission> What the caller holds. */
    private array $held = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->router = FormSamples::router();
        $this->person = PublicId::fromBits(str_repeat("\1", 16));
    }

    public function test_a_custom_method_that_names_its_action_asks_that_action_of_its_resource_and_not_its_verb(): void
    {
        $test = FormSamples::add($this->router, 'POST', '/tools/{toolId}/takeOutOfService', 'Tools\\TakeToolOutOfService', [CheckPermission::byPath(action: 'edit')]);
        $refuse = FormSamples::add($this->router, 'POST', '/hooks/{hookId}/refuse', 'Hooks\\RefuseHook', [CheckPermission::byPath(resource: 'webhookDelivery', action: 'replay')]);

        $this->held = [Permission::AccessToolTakeOutOfService];
        $this->assertPermissionMissing('access.tool.edit', $this->call($test), 'The verb\'s own key no longer answers.');
        $this->held = [Permission::AccessToolEdit];
        $this->assertSame(200, $this->call($test)->getStatusCode(), 'A holder of the action named passes.');
        $this->assertPermissionMissing('system.webhookDelivery.replay', $this->call($refuse), 'The resource named and the action named make the key.');
        $this->held = [Permission::SystemWebhookDeliveryReplay];
        $this->assertSame(200, $this->call($refuse)->getStatusCode());
    }

    public function test_built_in_as_well_a_named_action_answers_the_mine_twin_of_that_action(): void
    {
        $link = FormSamples::add($this->router, 'POST', '/people/{personId}/sendEmailConfirmationLink', 'People\\SendEmailConfirmationLink',
            [CheckPermission::byPath(action: 'edit', alsoFor: [Relationship::Own])]);
        $alone = FormSamples::add($this->router, 'POST', '/people/{personId}/identify', 'People\\IdentifyPerson', [CheckPermission::byPath(action: 'edit')]);

        $this->held = [Permission::MembersPersonMineEdit];
        $this->assertSame(200, $this->call($link)->getStatusCode(), 'Built in as well, the mine twin answers.');
        $this->assertPermissionMissing('members.person.edit', $this->call($alone), 'Built in for nobody, the mine twin is not asked.');
    }

    public function test_a_preview_asks_the_previewed_operations_key_and_built_in_as_well_its_mine_twin(): void
    {
        FormSamples::add($this->router, 'PATCH', '/people/{personId}', 'People\\ChangePerson', [CheckPermission::byPath(alsoFor: [Relationship::Own])]);
        $preview = FormSamples::add($this->router, 'POST', '/people/{personId}/changes/preview', 'People\\PreviewPersonChange',
            [CheckPermission::preview('changePerson', alsoFor: [Relationship::Own])]);
        $bare = FormSamples::add($this->router, 'POST', '/people/{personId}/other/preview', 'People\\PreviewOtherChange', [CheckPermission::preview('changePerson')]);

        $this->assertPermissionMissing('members.person.edit', $this->call($preview), 'The previewed operation\'s key is asked.');
        $this->held = [Permission::MembersPersonMineEdit];
        $this->assertSame(200, $this->call($preview)->getStatusCode(), 'Built in as well, as the previewed operation is, the mine twin answers.');
        $this->assertPermissionMissing('members.person.edit', $this->call($bare), 'A preview that names nobody asks the every-record key alone.');
    }

    public function test_the_walk_lets_a_shared_permission_differ_from_the_path_verb_and_finds_an_action_the_path_already_reads(): void
    {
        $routes = [
            FormSamples::add($this->router, 'POST', '/tools/{toolId}/takeOutOfService', 'Tools\\TakeToolOutOfService', [CheckPermission::byPath(action: 'edit')]),
            FormSamples::add($this->router, 'POST', '/tools/{toolId}/returnToService', 'Tools\\ReturnToolToService', [CheckPermission::byPath(action: 'returnToService')]),
            FormSamples::add($this->router, 'PATCH', '/people/{personId}', 'People\\ChangePerson', [CheckPermission::byPath(action: 'edit')]),
            FormSamples::add($this->router, 'PATCH', '/tools/{toolId}', 'Tools\\ChangeTool', [CheckPermission::byPath()]),
            FormSamples::add($this->router, 'POST', '/tools/{toolId}/outOfService/preview', 'Tools\\PreviewTakeOutOfService', [CheckPermission::preview('takeToolOutOfService')]),
        ];

        $this->assertSame([
            'POST api/v1/tools/{toolId}/returnToService: names its action returnToService, which its path\'s verb already reads as',
            'PATCH api/v1/people/{personId}: names its action edit, which its method already reads as',
        ], $this->walk()->findings($routes, false));
    }

    public function test_the_walk_finds_a_preview_off_its_path_or_wider_than_its_operation_and_an_action_no_operation_asks(): void
    {
        $routes = [
            FormSamples::add($this->router, 'PATCH', '/people/{personId}', 'People\\ChangePerson', [CheckPermission::byPath()]),
            FormSamples::add($this->router, 'POST', '/people/{personId}/changes/preview', 'People\\PreviewPersonChange',
                [CheckPermission::preview('changePerson', alsoFor: [Relationship::Own], inGoodStanding: true)]),
            FormSamples::add($this->router, 'POST', '/people/{personId}/cancel', 'People\\CancelPerson', [CheckPermission::preview('changePerson')]),
            FormSamples::add($this->router, 'POST', '/people/{personId}/identify', 'People\\IdentifyPerson', [CheckPermission::byPath(action: 'delete')]),
        ];

        $this->assertSame([
            'POST api/v1/people/{personId}/cancel: is a custom method whose permission members.person.edit does not ask its path\'s verb cancel',
            'POST api/v1/people/{personId}/changes/preview: is built in for own, which changePerson it previews is not',
            'POST api/v1/people/{personId}/identify: names its action, and asks members.person.delete, which no operation of its resource asks without naming it',
            'POST api/v1/people/{personId}/changes/preview: says good standing gives members.person.edit, which changePerson does not',
        ], $this->walk()->findings($routes, false));
    }

    /**
     * The route walk over the test's router, with no path rule's census, no parts declared so and the facts as they are.
     */
    private function walk(): PermissionRuleWalk
    {
        return new PermissionRuleWalk(new OperationDeclarations(new RoutePermission(FormSamples::frame(), $this->router)), new PathRule([], [], [], []), [], new PermissionFacts);
    }

    /**
     * Call the middleware for a route as the sample person's token, answered by what the test says they hold.
     *
     * @param  Route  $route  The route.
     */
    private function call(Route $route): Response
    {
        $request = Request::create('/'.$route->uri(), $route->methods()[0]);
        $request->setRouteResolver(static fn (): Route => $route);
        (new Caller(CredentialType::Token, $this->person, PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::Everything]))->keepOn($request);
        $middleware = new CheckPermission($this->answers(), new RecordingRefusedPermissions, new RoutePermission(FormSamples::frame(), $this->router), new NoKeyPermissions);
        $declaration = '';
        foreach ($route->middleware() as $entry) {
            if (str_starts_with($entry, CheckPermission::class.':')) {
                $declaration = substr($entry, strlen(CheckPermission::class) + 1);
            }
        }

        return $middleware->handle($request, static fn (): Response => new Response('passed'), ...explode(',', $declaration));
    }

    /**
     * A permission function that answers from the keys the test says the caller holds, at every record.
     */
    private function answers(): PermissionAnswer
    {
        $held = $this->held;

        return new readonly class($held) implements PermissionAnswer
        {
            /**
             * @param  list<Permission>  $held  What the caller holds.
             */
            public function __construct(private array $held) {}

            /**
             * Whether the caller holds any one of the keys, the first named in a refusal.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  Permission  ...$permissions  The keys, either one answering.
             */
            #[\Override]
            public function forOperation(Caller $caller, Permission ...$permissions): true|Refusal
            {
                return array_intersect(array_map(static fn (Permission $permission): string => $permission->value, $permissions),
                    array_map(static fn (Permission $permission): string => $permission->value, $this->held)) !== [] ? true : StandardRefusals::permissionMissing($permissions[0]);
            }

            /**
             * Whether the caller holds the key, or the first of the keys, at every record.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  Permission|list<Permission>  $permission  The key or keys.
             * @param  object  $record  The record, which changes nothing here.
             */
            #[\Override]
            public function forRecord(Caller $caller, Permission|array $permission, object $record): true|Refusal
            {
                return $this->forOperation($caller, ...(is_array($permission) ? $permission : [$permission]));
            }

            /**
             * Whether the caller holds the key.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  Permission  $permission  The key.
             */
            #[\Override]
            public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
            {
                return $this->forOperation($caller, $permission);
            }

            /**
             * No class of a person's fields: none is asked here.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  PublicId  $personId  The person.
             * @return list<VisibilityClass>
             */
            #[\Override]
            public function visibleClasses(Caller $caller, PublicId $personId): array
            {
                return [];
            }
        };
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
