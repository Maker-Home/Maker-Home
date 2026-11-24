<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\PermissionRoute;
use App\Http\Middleware\RateLimit;
use App\Services\Contract\OperationDescriber;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SchemaRegistry;
use App\Support\Permissions\RoutePermission;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Tests\Support\Permissions\FormSamples;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\Sketches\ListSketches;
use Tests\Unit\Contract\Samples\Sketches\ReadSketch;
use Tests\Unit\Contract\Samples\Sketches\RemoveSketch;

/**
 * What a route declares by a form that names no key reads back whole (docs/design.md API-10, PRM-15): the key
 * worked out, the form's word, whom it is built in for, alone or as well, and the keys its code also asks. Every
 * way it can be declared badly is a problem of the route, by name, and the contract carries `x-permission`,
 * `x-builtIn` and `x-alsoAsks` where a route declares them and nothing new where it does not.
 */
final class PermissionDeclarationsTest extends TestCase
{
    public function test_a_form_reads_back_its_key_its_word_whom_it_is_built_in_for_and_what_it_also_asks(): void
    {
        $router = FormSamples::router();
        $declarations = new OperationDeclarations(new RoutePermission(FormSamples::frame(), $router));
        $also = FormSamples::add($router, 'GET', '/people/{personId}', 'People\\ReadPerson', [
            CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer], inGoodStanding: true),
            AlsoAsks::using('members.dateOfBirth.view', 'members.person.correct'),
        ]);
        $alone = FormSamples::add($router, 'POST', '/events/{eventId}/people/{personId}/start', 'Events\\StartClass', [
            CheckPermission::byPath(resource: 'timeEntry', onlyForEach: ['eventId' => Relationship::Instructor, 'personId' => Relationship::Own]),
        ]);
        $marks = FormSamples::add($router, 'GET', '/people/{personId}/roles', 'People\\ListPersonRoles', [CheckPermission::byPath(resource: 'person', ownRecords: true, namingPerson: [VisibilityClass::SignIn])]);

        $read = $declarations->read($also);
        $this->assertSame(['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', Permission::MembersPersonView, 'byPath', ['own', 'payer'], [], false, true, ['members.dateOfBirth.view', 'members.dateOfBirth.edit', 'members.legalName.edit'], 'members.person.mine.view'],
            [$read->permissionKey, $read->permission, $read->permissionForm, $read->builtInFor, $read->builtInForEach, $read->builtInAlone, $read->heldInGoodStanding, $read->alsoAsks, $read->builtInKey()]);
        $start = $declarations->read($alone);
        $this->assertSame(['events.timeEntry.mine.start', null, [], ['eventId' => 'instructor', 'personId' => 'own'], true, false, 'events.timeEntry.mine.start'],
            [$start->permissionKey, $start->permission, $start->builtInFor, $start->builtInForEach, $start->builtInAlone, $start->isPublic(), $start->builtInKey()], 'A key that is no case is still asked: the operation is not public.');
        $named = $declarations->read($marks);
        $this->assertSame([true, true, [VisibilityClass::SignIn]], [$named->ownRecordsOnly, $named->namesPathPerson, $named->pathPersonClasses], 'Today\'s marks beside a form read back as today.');
    }

    public function test_a_route_of_todays_forms_reads_back_its_key_and_no_form(): void
    {
        $router = FormSamples::router();
        $route = FormSamples::add($router, 'GET', '/tools', 'Tools\\ListTools', [CheckPermission::using(Permission::AccessToolView)]);

        $read = (new OperationDeclarations(new RoutePermission(FormSamples::frame(), $router)))->read($route);

        $this->assertSame(['access.tool.view', null, [], false, []], [$read->permissionKey, $read->permissionForm, $read->builtInFor, $read->builtInAlone, $read->alsoAsks]);
    }

    public function test_each_way_of_declaring_a_form_badly_is_a_problem_of_the_route(): void
    {
        $router = FormSamples::router();
        $declarations = new OperationDeclarations(new RoutePermission(FormSamples::frame(), $router));
        $problems = static fn (array $declared, string $path = '/people/{personId}', string $method = 'GET'): array => $declarations->problems(FormSamples::add($router, $method, $path, 'People\\ReadPerson', array_values($declared)));

        $this->assertContains("declares its permission in a form it cannot read: the part 'level=high' is not one the form byPath takes", $problems([CheckPermission::class.':byPath,level=high']));
        $this->assertContains('declares its permission in a form it cannot read: the form partOf names no record', $problems([CheckPermission::class.':partOf']));
        $this->assertContains("builds its permission in for 'friend', which is no relationship of the catalogue and no other holder", $problems([CheckPermission::class.':byPath,alsoFor=friend']));
        $this->assertSame([], $problems([CheckPermission::byPath(alsoFor: [BuiltInHolder::GoodStanding, BuiltInHolder::SignedIn])], '/people/current'), 'Good standing and any signed-in person are holders as a relationship is.');
        $this->assertContains('builds its permission in for each record of the parameter courseId, which its path does not have', $problems([CheckPermission::byPath(onlyForEach: ['courseId' => Relationship::CourseInstructor, 'personId' => Relationship::Own])]));
        $this->assertContains('builds its permission in as well and alone at once: it declares alsoFor beside onlyFor', $problems([CheckPermission::byPath(alsoFor: [Relationship::Payer], onlyFor: [Relationship::Own])]));
        $this->assertContains('declares a permission whose key cannot be worked out: The path api/v1/quotePrice names no resource.', $problems([CheckPermission::byPath()], '/quotePrice', 'POST'));
        $this->assertContains("declares that it also asks 'everything', which is not a permission's key", $problems([CheckPermission::byPath(), AlsoAsks::using('everything')]));
        $this->assertContains('declares that it also asks members.person.edit twice', $problems([CheckPermission::byPath(), AlsoAsks::using('members.person.edit', 'members.person.edit')]));
        $this->assertContains('declares that it also asks permissions, and names none', $problems([CheckPermission::byPath(), AlsoAsks::using()]));
        $this->assertContains('declares its permission in a form it cannot read: the part resource is named twice', $problems([CheckPermission::class.':byPath,resource=person,resource=member']));
        $this->assertContains("builds its permission in for the relationship 'friend', which is not in the catalogue", $problems([CheckPermission::class.':byPath,onlyForEach=personId:friend']));
        $this->assertContains("declares its permission in a form it cannot read: the resource 'event.mine' is not one word in lowerCamelCase", $problems([CheckPermission::byPath(resource: 'event.mine')]));
        $this->assertContains("declares its permission in a form it cannot read: the resource 'mine' is not one word in lowerCamelCase", $problems([CheckPermission::byPath(resource: 'mine')]));
        $this->assertContains("declares its permission in a form it cannot read: the record 'Event' is not one word in lowerCamelCase", $problems([CheckPermission::partOf('Event')], '/events/{eventId}/text', 'PATCH'));
        $this->assertContains("declares its permission in a form it cannot read: the part 'onlyFor=own' is not one the form preview takes", $problems([CheckPermission::class.':preview,operation=retireArea,onlyFor=own']));
        $this->assertContains('declares inGoodStanding beside onlyFor, which asks nothing a role is given: built in alone, good standing is named among onlyFor', $problems([CheckPermission::byPath(onlyFor: [Relationship::Own], inGoodStanding: true)]));
        $this->assertContains('declares that its own code asks each record of members.person.view, which no holding may be limited for', $problems([CheckPermission::byPath(eachRecord: true)], '/people'));
    }

    public function test_a_holder_its_path_cannot_give_is_a_problem_and_one_it_can_is_not(): void
    {
        $router = FormSamples::router();
        $declarations = new OperationDeclarations(new RoutePermission(FormSamples::frame(), $router));
        $problems = static fn (string $declared, string $path, string $method = 'GET'): array => $declarations->problems(FormSamples::add($router, $method, $path, 'People\\ReadPerson', [$declared]));
        $noRecord = 'builds its permission in for the relationship payer, and its path names no record for it to reach: only eachRecord allows it, or ownRecords for own';
        $signedIn = 'builds its permission in for any signed-in person, and its path names a record: only an operation on the caller\'s own records alone (ownRecords) may';

        $this->assertContains($noRecord, $problems(CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Payer]), '/people'), 'A relationship reaches nothing on a path that names no record.');
        $this->assertNotContains($noRecord, $problems(CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Payer], eachRecord: true), '/people'), 'Unless the operation\'s own code asks each record.');
        $this->assertNotContains($noRecord, $problems(CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Payer]), '/people/{personId}'), 'A path that names a record gives it one to reach.');
        $this->assertSame([], $problems(CheckPermission::byPath(resource: 'token', onlyFor: [Relationship::Own], ownRecords: true), '/people/current/tokens'), 'On the caller\'s own records the person themselves is the caller.');
        $this->assertContains('builds its permission in for the relationship payer, and its path names no record for it to reach: only eachRecord allows it, or ownRecords for own', $problems(CheckPermission::byPath(resource: 'token', onlyFor: [Relationship::Payer], ownRecords: true), '/people/current/tokens'), 'Only own is the caller on the caller\'s own records.');

        $this->assertContains($signedIn, $problems(CheckPermission::byPath(onlyFor: [BuiltInHolder::SignedIn]), '/people/{personId}/tokens'), 'Any signed-in person may not be given another\'s records.');
        $this->assertSame([], $problems(CheckPermission::byPath(onlyFor: [BuiltInHolder::SignedIn], ownRecords: true), '/people/{personId}/tokens'), 'On the caller\'s own records alone it may.');
        $this->assertSame([], $problems(CheckPermission::byPath(resource: 'token', onlyFor: [BuiltInHolder::SignedIn]), '/people/current/tokens'), 'Nor on a path that names no record.');
    }

    public function test_a_part_names_the_record_of_the_path_above_it(): void
    {
        $router = FormSamples::router();
        $declarations = new OperationDeclarations(new RoutePermission(FormSamples::frame(), $router));
        // The sample controller is named by its class alone, and nothing calls it.
        $problems = static fn (string $record, string $method, string $path): array => array_values(array_filter($declarations->problems(FormSamples::add($router, $method, $path, 'Events\\SetEventPart', [CheckPermission::partOf($record)])),
            static fn (string $problem): bool => ! str_contains($problem, 'single-action controller')));

        $this->assertSame([], $problems('event', 'PATCH', '/events/{eventId}/text'));
        $this->assertSame([], $problems('eventRegistration', 'PUT', '/eventRegistrations/{eventRegistrationId}/completion'));
        $this->assertSame([], $problems('hardware', 'PUT', '/hardware/current/screen'), 'A record named by current is above its part too.');
        $this->assertContains('declares itself a part of the record event, which is no record its path names above its own part', $problems('event', 'PUT', '/eventRegistrations/{eventRegistrationId}/completion'), 'The record is the path\'s own, not another.');
        $this->assertContains('declares itself a part of the record event, which is no record its path names above its own part', $problems('event', 'DELETE', '/events/{eventId}'), 'A path that ends on the record itself names no part.');
        $this->assertContains('declares itself a part of the record hours, which is no record its path names above its own part', $problems('hours', 'PUT', '/events/{eventId}/hours'), 'The part does not name itself.');
    }

    public function test_the_application_gives_the_reader_of_a_route_s_key_its_own_router(): void
    {
        $this->app->forgetInstance(RoutePermission::class);

        $key = $this->app->make(RoutePermission::class)->keyOf('GET', 'api/v1/areas/{areaId}/retirementPreview', 'App\\Http\\Controllers\\Api\\Areas\\PreviewAreaRetirement', PermissionRoute::of(CheckPermission::preview('retireArea')));

        $this->assertSame(Permission::AccessAreaManage->value, $key, 'A preview is found among the application\'s own routes.');
    }

    public function test_the_contract_carries_the_key_whom_it_is_built_in_for_and_what_it_also_asks_and_nothing_where_a_route_declares_none(): void
    {
        $frame = new ContractFrame([...ContractFrame::TAGS, 'sketches' => ['area' => Area::Members, 'title' => 'Sketches', 'description' => 'Sample sketches.']]);
        $this->app->instance(ContractFrame::class, $frame);
        $this->app->forgetInstance(RoutePermission::class);
        $rest = [RateLimit::using(RateLimitClass::Admin), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $list = Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->get('/sketches', ListSketches::class)
            ->middleware([CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer], inGoodStanding: true, eachRecord: true), AlsoAsks::using('members.dateOfBirth.view'), ...$rest]);
        $read = Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->get('/sketches/{sketchId}', ReadSketch::class)
            ->middleware([CheckPermission::byPath(onlyForEach: ['sketchId' => Relationship::Own]), ...$rest]);
        $remove = Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->delete('/sketches/{sketchId}', RemoveSketch::class)
            ->middleware([CheckPermission::using(Permission::MembersPersonUpdate), ...$rest]);

        $listed = $this->described($list);
        $this->assertSame('members.sketch.view', $listed['x-permission']);
        $this->assertSame(['for' => ['own', 'payer', 'goodStanding']], $listed['x-builtIn']);
        $this->assertSame(['members.dateOfBirth.view'], $listed['x-alsoAsks']);
        $alone = $this->described($read);
        $this->assertArrayNotHasKey('x-permission', $alone, 'An operation built in alone asks nothing a role is given.');
        $this->assertSame(['forEach' => ['sketchId' => 'own']], $alone['x-builtIn']);
        $plain = $this->described($remove);
        $this->assertSame('members.person.update', $plain['x-permission']);
        $this->assertSame([], array_intersect(['x-builtIn', 'x-alsoAsks'], array_keys($plain)));
    }

    /**
     * The contract's operation of a route.
     *
     * @param  Route  $route  The route.
     * @return array<string, mixed>
     */
    private function described(Route $route): array
    {
        return $this->app->make(OperationDescriber::class)->describe($route, new SchemaRegistry(ContractFrame::SCHEMAS))['operation'];
    }
}
