<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Support\Api\OperationDeclarations;
use App\Support\Permissions\PermissionFacts;
use App\Support\Permissions\RoutePermission;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;
use Tests\Support\Api\PermissionRuleWalk;
use Tests\Support\Permissions\FormSamples;
use Tests\Support\Permissions\Tools\ReadToolHours;
use Tests\Support\Standards\PartType;
use Tests\Support\Standards\PathRule;

/**
 * The standards test's checks of how operations declare their permissions (docs/design.md API-10, PRM-15), each
 * failing a constructed route by name, once; and with the switch off, a route that names its key is held only to
 * what holds today.
 */
final class PermissionRuleWalkTest extends TestCase
{
    private Router $router;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->router = FormSamples::router();
    }

    public function test_each_check_fails_a_constructed_route_by_name(): void
    {
        $routes = $this->routes();

        $this->assertSame([
            'GET api/v1/tools: names its resource tool, which its path\'s own word already reads as',
            'POST api/v1/tools: asks access.tool.manage, whose action is not its method\'s, create, and it declares no form that allows another',
            'POST api/v1/tools/{toolId}/takeOutOfService: is a custom method whose permission access.tool.edit does not ask its path\'s verb takeOutOfService',
            'GET api/v1/people/{personId}/x: builds members.person.mine.view in for nobody',
            'GET api/v1/tools/{toolId}/hours: its controller names the permission access.tool.manage, which its route declares neither by its path nor by AlsoAsks',
            'PUT api/v1/tools/{toolId}/requirements: declares itself a part of its record, and setToolRequirements is no line of the census of parts declared so',
            'POST api/v1/tools/{toolId}/takeOutOfService: declares itself a part of its record, and its path ends in a verb',
            'PUT api/v1/tools/{toolId}/ageLines: declares itself a part of its record, and declares a credential change',
            'the census of parts declared so names setAreaHours, which no longer declares itself a part of its record',
            'GET api/v1/people/{personId}/y: names other people for members.person.mine.view than readPerson does',
            'the path rule: archiveTool (POST /tools/{toolId}/archive): a POST ends on a word that is no verb of the catalogue, at an address that is no collection',
            'the resource access.room of access.room.view has no group: no route names it by its path, and the facts give it none',
            'the tag tools: its operations ask permissions of the areas access, members',
        ], $this->walk()->findings($routes, true));
    }

    public function test_with_the_switch_off_a_route_that_names_its_key_is_held_only_to_what_holds_today(): void
    {
        $findings = $this->walk()->findings($this->routes(), false);

        $this->assertSame([
            'GET api/v1/tools: names its resource tool, which its path\'s own word already reads as',
            'POST api/v1/tools/{toolId}/takeOutOfService: is a custom method whose permission access.tool.edit does not ask its path\'s verb takeOutOfService',
            'GET api/v1/people/{personId}/x: builds members.person.mine.view in for nobody',
            'PUT api/v1/tools/{toolId}/requirements: declares itself a part of its record, and setToolRequirements is no line of the census of parts declared so',
            'POST api/v1/tools/{toolId}/takeOutOfService: declares itself a part of its record, and its path ends in a verb',
            'PUT api/v1/tools/{toolId}/ageLines: declares itself a part of its record, and declares a credential change',
            'the census of parts declared so names setAreaHours, which no longer declares itself a part of its record',
            'GET api/v1/people/{personId}/y: names other people for members.person.mine.view than readPerson does',
        ], $findings);
    }

    public function test_routes_that_keep_every_rule_pass(): void
    {
        $passing = [
            FormSamples::add($this->router, 'GET', '/tools', 'Tools\\ListTools', [CheckPermission::byPath(inGoodStanding: true)]),
            FormSamples::add($this->router, 'GET', '/tools/{toolId}', 'Tools\\ReadTool', [CheckPermission::byPath(alsoFor: [Relationship::Own], inGoodStanding: true)]),
            FormSamples::add($this->router, 'POST', '/tools/{toolId}/returnToService', 'Tools\\ReturnToolToService', [CheckPermission::byPath()]),
            FormSamples::add($this->router, 'POST', '/tools/{toolId}/check', 'Tools\\CheckTool', [CheckPermission::allPermissions()]),
            FormSamples::add($this->router, 'PUT', '/tools/{toolId}/hours', 'Tools\\SetToolHours', [CheckPermission::partOf('tool')]),
            $this->router->addRoute(['GET'], 'api/v1/tools/{toolId}/hours', ['uses' => ReadToolHours::class.'@__invoke'])->middleware([
                OperationDeclarations::GROUP, CheckPermission::byPath(resource: 'toolHours'), AlsoAsks::using('access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view'),
                ...array_slice(FormSamples::add(FormSamples::router(), 'GET', '/x', 'Tools\\X', [CheckPermission::byPath()])->middleware(), 2),
            ]),
        ];
        $walk = new PermissionRuleWalk($this->declarations(), new PathRule(['/tools/*/hours' => ['PUT']], [], [], []), ['setToolHours' => PartType::Fact], new PermissionFacts(groups: ['access.toolHours' => 'tools', 'access.area' => 'areas']));

        $this->assertSame([], $walk->findings($passing, true));
    }

    public function test_one_key_one_set_of_holders_a_put_that_creates_two_tags_of_one_resource_and_a_public_controller_each_fail(): void
    {
        $routes = [
            FormSamples::add($this->router, 'GET', '/tools', 'Tools\\ListTools', [CheckPermission::byPath(inGoodStanding: true)]),
            FormSamples::add($this->router, 'GET', '/tools/{toolId}', 'Tools\\ReadTool', [CheckPermission::byPath()]),
            FormSamples::add($this->router, 'GET', '/tools/{toolId}/near', 'Tools\\ListToolsNear', [CheckPermission::byPath(resource: 'tool', onlyFor: [BuiltInHolder::GoodStanding])]),
            FormSamples::add($this->router, 'PUT', '/people/{personId}/guardians/{guardianId}', 'People\\AddGuardian', [CheckPermission::using(Permission::MembersPersonCreate)]),
            FormSamples::add($this->router, 'GET', '/people', 'People\\ListPeople', [CheckPermission::byPath()]),
            FormSamples::add($this->router, 'GET', '/rooms', 'Tools\\ListRooms', [CheckPermission::byPath()]),
            FormSamples::add($this->router, 'GET', '/rooms/{roomId}', 'Areas\\ReadRoom', [CheckPermission::byPath()]),
            $this->router->addRoute(['GET'], 'api/v1/toolHours', ['uses' => ReadToolHours::class.'@__invoke'])->middleware([
                OperationDeclarations::GROUP, CheckPermission::public(),
                ...array_slice(FormSamples::add(FormSamples::router(), 'GET', '/x', 'Tools\\X', [CheckPermission::public()])->middleware(), 2),
            ]),
        ];

        $findings = $this->walk()->findings($routes, true);

        $this->assertContains('GET api/v1/tools/{toolId}: does not say good standing gives access.tool.view, which listTools does', $findings);
        $this->assertContains('GET api/v1/tools/{toolId}/near: builds access.tool.view in alone, which listTools lets a role be given', $findings);
        $this->assertContains('PUT api/v1/people/{personId}/guardians/{guardianId}: is a PUT that asks members.person.create: an operation that makes a record is a POST to its collection, and a PUT asks edit', $findings);
        $this->assertContains('the resource access.room is named at its collection or record by routes of two tags: tools, areas', $findings);
        $this->assertContains('GET api/v1/toolHours: its controller names the permission access.tool.manage, which its route declares neither by its path nor by AlsoAsks', $findings, 'A public operation\'s controller is read too.');
        $this->assertContains('the facts give the resource members.person a group, which its routes place in people', $this->walkWithGroup()->findings([$routes[4]], true));
    }

    /**
     * The walk with a group the facts need not give.
     */
    private function walkWithGroup(): PermissionRuleWalk
    {
        return new PermissionRuleWalk($this->declarations(), new PathRule([], [], [], []), [], new PermissionFacts(groups: ['members.person' => 'people']));
    }

    /**
     * The constructed routes, each breaking one check.
     *
     * @return list<Route>
     */
    private function routes(): array
    {
        return [
            FormSamples::add($this->router, 'GET', '/tools', 'Tools\\ListTools', [CheckPermission::byPath(resource: 'tool')]),
            FormSamples::add($this->router, 'POST', '/tools', 'Tools\\CreateTool', [CheckPermission::using(Permission::AccessToolManage)]),
            FormSamples::add($this->router, 'PUT', '/tools/{toolId}/requirements', 'Tools\\SetToolRequirements', [CheckPermission::partOf('tool')]),
            FormSamples::add($this->router, 'POST', '/tools/{toolId}/takeOutOfService', 'Tools\\TakeToolOutOfService', [CheckPermission::partOf('tool')]),
            FormSamples::add($this->router, 'PUT', '/tools/{toolId}/ageLines', 'Tools\\SetToolAgeLines', [CheckPermission::partOf('tool'), ChangesCredentials::using(CredentialChange::Password)]),
            FormSamples::add($this->router, 'POST', '/tools/{toolId}/check', 'Tools\\CheckTool', [CheckPermission::allPermissions()]),
            FormSamples::add($this->router, 'GET', '/people/{personId}/x', 'People\\ReadPersonX', [CheckPermission::byPath(resource: 'person', onlyFor: [])]),
            $this->router->addRoute(['GET'], 'api/v1/tools/{toolId}/hours', ['uses' => ReadToolHours::class.'@__invoke'])->middleware([
                OperationDeclarations::GROUP, CheckPermission::byPath(resource: 'toolHours'), AlsoAsks::using('access.area.view', 'access.room.view'),
                ...array_slice(FormSamples::add(FormSamples::router(), 'GET', '/x', 'Tools\\X', [CheckPermission::byPath()])->middleware(), 2),
            ]),
            FormSamples::add($this->router, 'GET', '/people/{personId}', 'Tools\\ReadToolPerson', [CheckPermission::using(Permission::MembersPersonView)]),
            FormSamples::add($this->router, 'GET', '/people/{personId}/z', 'People\\ReadPerson', [CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Own])]),
            FormSamples::add($this->router, 'GET', '/people/{personId}/y', 'People\\ReadPersonY', [CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Payer])]),
            FormSamples::add($this->router, 'POST', '/tools/{toolId}/archive', 'Tools\\ArchiveTool', [CheckPermission::byPath()]),
        ];
    }

    /**
     * The walk over the constructed routes, with a census of parts declared so that names one route gone.
     */
    private function walk(): PermissionRuleWalk
    {
        return new PermissionRuleWalk($this->declarations(), new PathRule(['/tools/*/requirements' => ['PUT'], '/tools/*/ageLines' => ['PUT']], [], [], []),
            ['setAreaHours' => PartType::Fact, 'takeToolOutOfService' => PartType::Fact, 'setToolAgeLines' => PartType::Fact], new PermissionFacts(groups: ['access.toolHours' => 'tools', 'access.area' => 'areas', 'members.person' => 'people']));
    }

    /**
     * The reader of declarations, over the test's router and the samples' tags.
     */
    private function declarations(): OperationDeclarations
    {
        return new OperationDeclarations(new RoutePermission(FormSamples::frame(), $this->router));
    }
}
