<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Relationship;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\PermissionRoute;
use App\Support\Api\OperationDeclarations;
use App\Support\Permissions\RoutePermission;
use Illuminate\Routing\Router;
use Tests\Support\Permissions\FormSamples;
use Tests\TestCase;

/**
 * The guards a route's form is held to (`docs/requirements/members.md`, PRM-15): whom an operation on the caller's own
 * records alone may build its permission in for, and which record a part of a record may name.
 */
final class PermissionGuardsTest extends TestCase
{
    public function test_an_operation_on_the_callers_own_records_may_build_in_each_relationship_that_reaches_them_and_no_other(): void
    {
        $router = FormSamples::router();
        $declarations = new OperationDeclarations(new RoutePermission(FormSamples::frame(), $router));
        $problems = static fn (Relationship $relationship): array => self::reach($declarations->problems(FormSamples::add($router, 'GET', '/people/current/tokens', 'People\\ListTokens', [
            CheckPermission::byPath(resource: 'token', onlyFor: [$relationship], ownRecords: true),
        ])));

        foreach (PermissionRoute::OWN_RECORD_RELATIONSHIPS as $relationship) {
            $this->assertSame([], $problems($relationship), "{$relationship->value} reaches the caller's own records.");
        }
        $this->assertNotSame([], $problems(Relationship::Payer), 'A payer is no relationship to the caller\'s own records.');
        $this->assertNotSame([], self::reach($declarations->problems(FormSamples::add($router, 'GET', '/people/current/sessions', 'People\\ListSessions', [
            CheckPermission::byPath(resource: 'session', onlyFor: [Relationship::Student]),
        ]))), 'Without ownRecords no relationship reaches a path that names no record.');
    }

    public function test_a_part_may_name_a_word_of_the_path_above_it(): void
    {
        [$router, $declarations] = self::declarations();

        $this->assertSame([], self::part($declarations, $router, 'session', 'PATCH', '/sessions/{sessionId}/hours'));
        $this->assertNotSame([], self::part($declarations, $router, 'tool', 'PATCH', '/sessions/{sessionId}/hours'), 'A word the path does not name above its part.');
    }

    public function test_a_part_may_name_a_resource_the_facts_declare_a_part_of_a_word_above_it(): void
    {
        [$router, $declarations] = self::declarations();

        $this->assertSame([], self::part($declarations, $router, 'sessionLink', 'PATCH', '/sessions/{sessionId}/text'), 'The facts declare sessionLink a part of session.');
        $this->assertNotSame([], self::part($declarations, $router, 'sessionLink', 'PATCH', '/tools/{toolId}/text'), 'sessionLink is a part of session, which this path does not name.');
    }

    public function test_a_part_may_name_the_resource_a_route_at_its_records_own_address_names(): void
    {
        [$router, $declarations] = self::declarations();
        FormSamples::add($router, 'GET', '/taskLists/{taskListKey}/tasks/{taskId}', 'Hooks\\ReadTask', [CheckPermission::byPath(resource: 'workItem')]);

        $this->assertSame([], self::part($declarations, $router, 'workItem', 'POST', '/taskLists/{taskListKey}/tasks/{taskId}/notes'), 'The record\'s own address names it workItem.');
        [$bare, $fresh] = self::declarations();
        $this->assertNotSame([], self::part($fresh, $bare, 'workItem', 'POST', '/taskLists/{taskListKey}/tasks/{taskId}/notes'), 'No route at the record\'s address names it so.');
    }

    public function test_a_part_may_name_the_resource_a_custom_method_at_its_records_own_address_names(): void
    {
        [$router, $declarations] = self::declarations();
        FormSamples::add($router, 'POST', '/taskLists/{taskListKey}/tasks/{taskId}/take', 'Hooks\\TakeTask', [CheckPermission::byPath(resource: 'workItem')]);

        $this->assertSame([], self::part($declarations, $router, 'workItem', 'POST', '/taskLists/{taskListKey}/tasks/{taskId}/notes'), 'A custom method at the record\'s address names it workItem.');
        [$other, $fresh] = self::declarations();
        FormSamples::add($other, 'POST', '/taskLists/{taskListKey}/tasks/{taskId}/notes/archive', 'Hooks\\ArchiveTaskNotes', [CheckPermission::byPath(resource: 'workItem')]);
        $this->assertNotSame([], self::part($fresh, $other, 'workItem', 'POST', '/taskLists/{taskListKey}/tasks/{taskId}/notes'), 'A route below the record\'s address names nothing of it.');
    }

    public function test_a_parts_path_may_end_on_the_parts_own_id(): void
    {
        [$router, $declarations] = self::declarations();

        $this->assertSame([], self::part($declarations, $router, 'session', 'DELETE', '/sessions/{sessionId}/pictures/{pictureId}'));
        $this->assertNotSame([], self::part($declarations, $router, 'picture', 'DELETE', '/sessions/{sessionId}/pictures/{pictureId}'), 'The part does not name itself.');
    }

    /**
     * A router and the reader of its routes.
     *
     * @return array{0: Router, 1: OperationDeclarations}
     */
    private static function declarations(): array
    {
        $router = FormSamples::router();

        return [$router, new OperationDeclarations(new RoutePermission(FormSamples::frame(), $router))];
    }

    /**
     * The guards' problems of a route declared a part of a record.
     *
     * @param  OperationDeclarations  $declarations  The reader.
     * @param  Router  $router  Its router.
     * @param  string  $record  The record the part names.
     * @param  string  $method  The route's method.
     * @param  string  $path  The route's path.
     * @return list<string>
     */
    private static function part(OperationDeclarations $declarations, Router $router, string $record, string $method, string $path): array
    {
        return self::reach($declarations->problems(FormSamples::add($router, $method, $path, 'Events\\SetSessionPart', [CheckPermission::partOf($record)])));
    }

    /**
     * The problems of what a form builds in or names as its record, and none of the others.
     *
     * @param  list<string>  $problems  Every problem of a route.
     * @return list<string>
     */
    private static function reach(array $problems): array
    {
        return array_values(array_filter($problems, static fn (string $problem): bool => str_contains($problem, 'no record') || str_contains($problem, 'part of the record')));
    }
}
