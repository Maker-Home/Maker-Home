<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Enums\Catalogue\Relationship;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\PermissionRoute;
use App\Support\Permissions\RoutePermission;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Permissions\FormSamples;

/**
 * The key a route's form asks, worked out by rule from its method, its path and its tag (docs/design.md API-10,
 * PRM-1, PRM-15): the path's last resource, the method's action or the verb the path ends in, the tag's area.
 */
final class RoutePermissionTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public static function keys(): array
    {
        return [
            'a read of a list' => ['GET', '/tools', 'Tools\\ListTools', CheckPermission::byPath(), 'access.tool.view'],
            'a read of a record' => ['GET', '/people/{personId}', 'People\\ReadPerson', CheckPermission::byPath(), 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view'],
            'a create' => ['POST', '/people', 'People\\CreatePerson', CheckPermission::byPath(), 'members.person.create'],
            'a change by PATCH' => ['PATCH', '/tools/{toolId}', 'Tools\\ChangeTool', CheckPermission::byPath(), 'access.tool.edit'],
            'a change by PUT' => ['PUT', '/events/{eventId}/meetings', 'Events\\SetEventMeetings', CheckPermission::byPath(), 'events.meeting.edit'],
            'a removal' => ['DELETE', '/tools/{toolId}', 'Tools\\RetireTool', CheckPermission::byPath(), 'access.tool.delete'],
            'a custom method' => ['POST', '/events/{eventId}/publish', 'Events\\PublishEvent', CheckPermission::byPath(), 'events.event.publish'],
            'a verb after a collection' => ['POST', '/people/{personId}/secondFactors/reset', 'People\\ResetSecondFactor', CheckPermission::byPath(), 'members.secondFactor.reset'],
            'a verb under another method is a word' => ['GET', '/events/{eventId}/publish', 'Events\\ReadPublish', CheckPermission::byPath(), 'events.publish.view'],
            'current is passed over' => ['GET', '/tools/current', 'Tools\\ReadCurrentTool', CheckPermission::byPath(), 'access.tool.view'],
            'a named resource' => ['GET', '/events/{eventId}/roster', 'Events\\ListEventRoster', CheckPermission::byPath(resource: 'eventRoster'), 'events.eventRoster.view'],
            'a named resource keeps the verb' => ['POST', '/hooks/{hookId}/replay', 'Hooks\\ReplayHook', CheckPermission::byPath(resource: 'webhookDelivery'), 'system.webhookDelivery.replay'],
            'a part read' => ['GET', '/tools/{toolId}/hours', 'Tools\\ReadToolHours', CheckPermission::partOf('tool'), 'access.tool.view'],
            'a part set' => ['PUT', '/tools/{toolId}/hours', 'Tools\\SetToolHours', CheckPermission::partOf('tool'), 'access.tool.edit'],
            'a part cleared' => ['DELETE', '/tools/{toolId}/hours', 'Tools\\ClearToolHours', CheckPermission::partOf('tool'), 'access.tool.edit'],
            'All permissions' => ['POST', '/tools', 'Tools\\CreateTool', CheckPermission::allPermissions(), 'system.globalAdmin'],
            'built in alone asks the mine key' => ['GET', '/people/{personId}', 'People\\ReadPerson', CheckPermission::byPath(onlyFor: [Relationship::Own]), 'members.person.mine.view'],
            'built in for each alone asks the mine key' => ['POST', '/events/{eventId}/people/{personId}/start', 'Events\\StartClass', CheckPermission::byPath(resource: 'timeEntry', onlyForEach: ['eventId' => Relationship::Instructor, 'personId' => Relationship::Own]), 'events.timeEntry.mine.start'],
            'built in as well asks the every-record key' => ['GET', '/people/{personId}', 'People\\ReadPerson', CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer]), 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view'],
            'good standing beside a role asks the every-record key' => ['GET', '/tools', 'Tools\\ListTools', CheckPermission::byPath(inGoodStanding: true), 'access.tool.view'],
            'built in alone for any signed-in person asks the mine key' => ['GET', '/people/{personId}/tokens', 'People\\ListPersonTokens', CheckPermission::byPath(onlyFor: [BuiltInHolder::SignedIn]), 'members.token.mine.view'],
            'built in alone for good standing alone asks the every-record key' => ['GET', '/people/directory', 'People\\SearchDirectory', CheckPermission::byPath(resource: 'websiteDirectory', onlyFor: [BuiltInHolder::GoodStanding]), 'members.websiteDirectory.view'],
            'built in alone for good standing with another asks the mine key' => ['GET', '/people/{personId}', 'People\\ReadPerson', CheckPermission::byPath(onlyFor: [BuiltInHolder::GoodStanding, Relationship::Payer]), 'members.person.mine.view'],
            'built in as well for good standing asks the every-record key' => ['GET', '/people/{personId}/referrals', 'People\\ListPersonReferrals', CheckPermission::byPath(resource: 'personReferral', alsoFor: [BuiltInHolder::GoodStanding]), 'members.personReferral.view'],
        ];
    }

    #[DataProvider('keys')]
    public function test_a_form_asks_the_key_the_rule_gives(string $method, string $path, string $controller, string $form, string $key): void
    {
        $routes = new RoutePermission(FormSamples::frame(), FormSamples::router());

        $this->assertSame($key, $routes->keyOf($method, 'api/v1'.$path, FormSamples::CONTROLLERS.$controller, PermissionRoute::of($form)));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function singulars(): array
    {
        return [
            'people' => ['people', 'person'],
            'ies' => ['discountCodeCategories', 'discountCodeCategory'],
            'sses' => ['addresses', 'address'],
            'xes' => ['taxes', 'tax'],
            'ches' => ['batches', 'batch'],
            's' => ['tools', 'tool'],
            'ss' => ['access', 'access'],
            'no ending' => ['hardware', 'hardware'],
            'a part' => ['privatePhoto', 'privatePhoto'],
        ];
    }

    #[DataProvider('singulars')]
    public function test_a_word_is_read_in_the_singular(string $word, string $singular): void
    {
        $this->assertSame($singular, RoutePermission::singular($word));
    }

    public function test_a_preview_asks_what_the_operation_it_names_asks_and_keeps_it(): void
    {
        $router = FormSamples::router();
        $retire = FormSamples::add($router, 'DELETE', '/tools/{toolId}', 'Tools\\RetireTool', [CheckPermission::byPath()]);
        FormSamples::add($router, 'GET', '/tools/{toolId}/retirementPreview', 'Tools\\PreviewToolRetirement', [CheckPermission::preview('retireTool')]);
        $routes = new RoutePermission(FormSamples::frame(), $router);

        $this->assertSame('access.tool.delete', $routes->keyOf('GET', 'api/v1/tools/{toolId}/retirementPreview', FormSamples::CONTROLLERS.'Tools\\PreviewToolRetirement', PermissionRoute::of(CheckPermission::preview('retireTool'))));
        $retire->action['middleware'] = [CheckPermission::byPath(resource: 'area')];
        $this->assertSame('access.tool.delete', $routes->keyOf('GET', 'api/v1/tools/{toolId}/retirementPreview', FormSamples::CONTROLLERS.'Tools\\PreviewToolRetirement', PermissionRoute::of(CheckPermission::preview('retireTool'))), 'The key is worked out once for the process.');
    }

    public function test_a_preview_of_an_operation_of_todays_forms_asks_its_key(): void
    {
        $router = FormSamples::router();
        $router->addRoute(['DELETE'], 'api/v1/tools/{toolId}', ['uses' => FormSamples::CONTROLLERS.'Tools\\RetireTool@__invoke'])->middleware([CheckPermission::class.':access.tool.manage']);

        $this->assertSame('access.tool.create', 'access.tool.delete', 'access.tool.edit', (new RoutePermission(FormSamples::frame(), $router))->keyOf('GET', 'api/v1/tools/{toolId}/x', FormSamples::CONTROLLERS.'Tools\\PreviewToolRetirement', PermissionRoute::of(CheckPermission::preview('retireTool'))));
    }

    public function test_a_preview_of_no_route_and_a_path_that_names_no_resource_and_a_tag_with_no_area_cannot_be_worked_out(): void
    {
        $routes = new RoutePermission(FormSamples::frame(), new Router(new Dispatcher));
        $failures = [];
        foreach ([
            static fn (): string => $routes->keyOf('GET', 'api/v1/tools/x', FormSamples::CONTROLLERS.'Tools\\PreviewToolRetirement', PermissionRoute::of(CheckPermission::preview('retireTool'))),
            static fn (): string => $routes->keyOf('POST', 'api/v1/quotePrice', FormSamples::CONTROLLERS.'Tools\\QuotePrice', PermissionRoute::of(CheckPermission::byPath())),
            static fn (): string => $routes->keyOf('GET', 'api/v1/rooms', FormSamples::CONTROLLERS.'Rooms\\ListRooms', PermissionRoute::of(CheckPermission::byPath())),
        ] as $work) {
            try {
                $work();
            } catch (\LogicException $failure) {
                $failures[] = $failure->getMessage();
            }
        }

        $this->assertSame([
            'No route is the operation retireTool, which a preview names.',
            'The path api/v1/quotePrice names no resource.',
            'The contract frame declares no tag rooms.',
        ], $failures);
    }

    public function test_a_preview_that_comes_back_to_itself_fails_and_a_route_outside_the_api_is_no_operation(): void
    {
        $router = FormSamples::router();
        FormSamples::add($router, 'GET', '/tools/{toolId}/firstPreview', 'Tools\\PreviewFirst', [CheckPermission::preview('previewSecond')]);
        FormSamples::add($router, 'GET', '/tools/{toolId}/secondPreview', 'Tools\\PreviewSecond', [CheckPermission::preview('previewFirst')]);
        $router->addRoute(['DELETE'], 'admin/tools/{toolId}', ['uses' => FormSamples::CONTROLLERS.'Tools\\RetireTool@__invoke'])->middleware([CheckPermission::class.':access.tool.manage']);
        $routes = new RoutePermission(FormSamples::frame(), $router);
        $failures = [];
        foreach (['previewFirst', 'retireTool'] as $previewed) {
            try {
                $routes->keyOf('GET', 'api/v1/tools/{toolId}/x', FormSamples::CONTROLLERS.'Tools\\PreviewX', PermissionRoute::of(CheckPermission::preview($previewed)));
            } catch (\LogicException $failure) {
                $failures[] = $failure->getMessage();
            }
        }

        $this->assertSame(['The preview of previewFirst comes back to itself.', 'No route is the operation retireTool, which a preview names.'], $failures);
    }

    public function test_the_mine_key_beside_an_every_record_key_has_mine_before_its_action(): void
    {
        $this->assertSame('money.invoice.mine.view', RoutePermission::mineKeyOf('money.invoice.view', 'money.invoice.mine.view'));
    }
}
