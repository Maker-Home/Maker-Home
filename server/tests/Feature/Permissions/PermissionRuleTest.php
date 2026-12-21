<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Verb;
use App\Services\Contract\PermissionCatalogue;
use App\Support\Permissions\RoutePermission;
use App\Support\Permissions\StartingRoles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Standards\PathFailure;
use Tests\Support\Standards\PathRoute;
use Tests\Support\Standards\PathRule;
use Tests\TestCase;

/**
 * The rule every permission and every path keeps (docs/design.md API-10, PRM-1): a path the rule refuses fails
 * for its reason beside the API's own routes; every key is a resource and an action but three; every action is a
 * standard one or a verb of the catalogue; every custom method asks its path's verb, but the small verbs that ask a
 * permission that already exists; and a mine key is held by its relationships alone, never by a role, a
 * certification or a device's preset. The grid every screen draws (ADM-3) is the generated catalogue's: each row a
 * group of its area's in the API's order, every permission a role can be given in one cell or on one tick of its
 * own row, and the starting roles' cells and ticks those of PRM-3's table in the design, read from the design itself.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class PermissionRuleTest extends TestCase
{
    /** The three keys that are no resource and action. */
    private const array NOT_RESOURCE_AND_ACTION = ['system.globalAdmin', 'system.callerAddress.state', 'system.signIn.pass'];

    /** The three permissions of a person's private details, each an extra tick of the People row. */
    private const array PRIVATE_DETAILS = ['members.dateOfBirth.edit', 'members.legalName.edit', 'members.privatePhoto.edit'];

    /** How many permissions each starting role but the system admin holds, in the order of PRM-3's table. */
    private const array STARTING_COUNTS = ['Board member' => 173, 'Membership' => 155, 'Treasurer' => 109, 'Events' => 151, 'Communications' => 72, 'Employee' => 93];

    /** The column each letter of PRM-3's table stands for. */
    private const array COLUMNS = ['V' => 'view', 'C' => 'create', 'E' => 'edit', 'D' => 'delete'];

    /** The previews whose permission is All permissions, not their path's verb. */
    private const array PREVIEWS = ['previewRoleNeeds', 'previewCertificationPermissions'];

    /** The small verbs that ask a permission that already exists, with the permission each asks (ADM-3). */
    private const array SHARING = [
        'previewItemAssignment' => 'members.recurringItem.create',
        'previewMembershipPlanChange' => 'members.membershipPlanChange.create',
        'previewNotification' => 'messages.notification.edit',
        'previewBroadcast' => 'messages.broadcast.edit',
        'sendNotificationTest' => 'messages.notification.edit',
        'sendBroadcastTest' => 'messages.broadcast.edit',
        'sendEmailConfirmationLink' => 'members.person.edit',
        'sendMembershipPersonSetUpLink' => 'members.membershipPerson.create',
        'confirmUnitEmpty' => 'members.itemUnit.edit',
        'declineReimbursementRequest' => 'money.reimbursementRequest.approve',
        'voidReimbursementRequest' => 'money.reimbursementRequest.approve',
        'markSessionListingPosted' => 'events.session.edit',
        'sendRecoveryCaseReminder' => 'money.recoveryCase.edit',
        'refuseIncomingWebhook' => 'system.incomingWebhook.replay',
        'testPlugin' => 'system.plugin.enable',
        'finishPluginConnection' => 'system.plugin.connect',
        'disconnectPlugin' => 'system.plugin.connect',
        'repostAccountingPosting' => 'money.accountingPosting.retry',
        'lockHardware' => 'access.hardware.unlock',
    ];

    /**
     * Each constructed path the rule refuses, with its reason.
     *
     * @return array<string, array{0: string, 1: string, 2: PathFailure}>
     */
    public static function wrongPaths(): array
    {
        return [
            'an undeclared verb' => ['POST', '/programs/{programId}/archive', PathFailure::UndeclaredVerb],
            'a POST that ends on a part' => ['POST', '/people/{personId}/photo', PathFailure::PostOnPart],
            'a verb under another method' => ['PUT', '/sessions/{sessionId}/publish', PathFailure::VerbNotPost],
            'a verb not last' => ['POST', '/sessions/{sessionId}/publish/notes', PathFailure::VerbNotLast],
            // No address of the API holds notes as a collection, so a collection that is one elsewhere is payments.
            'a collection at another address only' => ['POST', '/refundOrders/{refundOrderId}/payments', PathFailure::CollectionElsewhere],
            'a part outside the census' => ['DELETE', '/people/{personId}/invoices', PathFailure::PartNotInCensus],
        ];
    }

    #[DataProvider('wrongPaths')]
    public function test_a_wrong_path_beside_the_api_s_own_fails_for_its_reason(string $method, string $path, PathFailure $reason): void
    {
        $wrong = new PathRoute($method, $path, 'wrongSample');

        $failures = array_values(array_filter((new PathRule)->judge([...$this->apiRoutes(), $wrong]), static fn (array $found): bool => $found['route'] === $wrong->label()));

        $this->assertContains($reason, array_column($failures, 'failure'), "{$method} {$path}: ".implode(', ', array_map(static fn (PathFailure $failure): string => $failure->value, array_column($failures, 'failure'))));
    }

    public function test_every_key_is_a_resource_and_an_action_but_three(): void
    {
        foreach (Permission::cases() as $permission) {
            $parts = explode('.', $permission->value);
            $shaped = count($parts) === ($permission->isMine() ? 4 : 3) && $permission->resource() !== null && $permission->action() !== null;
            $this->assertSame(! in_array($permission->value, self::NOT_RESOURCE_AND_ACTION, true), $shaped, $permission->value);
        }
    }

    public function test_every_action_is_a_standard_one_or_a_verb_of_the_catalogue(): void
    {
        $actions = ['view', 'create', 'edit', 'delete', ...array_map(static fn (Verb $verb): string => $verb->value, Verb::cases())];
        foreach (Permission::cases() as $permission) {
            if ($permission->action() !== null) {
                $this->assertContains($permission->action(), $actions, $permission->value);
            }
        }
    }

    public function test_every_custom_method_asks_its_path_s_verb_but_the_two_previews_and_the_small_verbs_that_share_a_permission(): void
    {
        $checked = 0;
        $shared = [];
        foreach ($this->operations() as $operation) {
            $verb = RoutePermission::verbOf(strtoupper($operation['method']), $operation['path']);
            if ($verb === null) {
                continue;
            }
            $checked++;
            $permission = $operation['x-permission'] ?? null;
            if (in_array($operation['operationId'], self::PREVIEWS, true)) {
                $this->assertSame(RoutePermission::ALL_PERMISSIONS, $permission, $operation['operationId']);

                continue;
            }
            if (isset(self::SHARING[$operation['operationId']])) {
                $shared[$operation['operationId']] = $permission;

                continue;
            }
            if ($permission === null || $permission === 'public') {
                continue;
            }
            $this->assertSame($verb->value, Permission::from($permission)->action(), $operation['operationId']);
        }
        $this->assertGreaterThan(0, $checked);
        $sharing = self::SHARING;
        ksort($sharing);
        ksort($shared);
        $this->assertSame($sharing, $shared, 'Each small verb asks the permission it shares, and no key of its own.');
    }

    public function test_no_every_record_key_is_built_in_for_a_relationship(): void
    {
        foreach (Permission::cases() as $permission) {
            if (! $permission->isMine()) {
                $this->assertSame([], $permission->builtInRelationships(), $permission->value);
            }
        }
    }

    public function test_no_mine_key_may_be_held_by_a_role_a_certification_or_a_device_s_preset(): void
    {
        foreach (Permission::cases() as $permission) {
            if ($permission->isMine()) {
                $this->assertFalse($permission->isGrantable(), $permission->value);
            }
        }
        foreach (HardwareType::cases() as $type) {
            foreach ($type->preset()->permissions as $permission) {
                $this->assertFalse($permission->isMine(), "{$type->value}: {$permission->value}");
            }
        }
    }

    public function test_every_permission_a_role_can_be_given_is_in_one_cell_or_on_one_tick_of_its_own_row(): void
    {
        $catalogue = $this->catalogue();
        $rows = [];
        foreach ($catalogue['permissionRows'] as $row) {
            $rows[$row['name']] = $row;
        }
        $ticked = [];
        foreach ($rows as $row) {
            foreach ($row['ticks'] as $tick) {
                foreach ($tick['permissions'] as $key) {
                    $ticked[$key][] = $row['name'].'/'.$tick['name'];
                }
            }
        }
        foreach ($catalogue['permissions'] as $key => $entry) {
            $permission = Permission::from($key);
            if (! $permission->isGrantable() || in_array($key, self::NOT_RESOURCE_AND_ACTION, true)) {
                $this->assertArrayNotHasKey('row', $entry, $key.' is on no row.');
                $this->assertArrayNotHasKey($key, $ticked, $key.' is on no tick.');

                continue;
            }
            $this->assertArrayHasKey('row', $entry, $key.' is on a row.');
            $row = $rows[$entry['row']] ?? null;
            $this->assertNotNull($row, $key.': its row is a row of the grid.');
            $this->assertSame([$row['area'], $row['group']], [$entry['area'], $entry['group']], $key.' is of its row\'s area and group.');
            $this->assertNotSame(isset($entry['column']), isset($entry['tick']), $key.' is in a cell or on a tick, and not both.');
            if (isset($entry['column'])) {
                $this->assertContains($entry['column'], self::COLUMNS, $key);
                $this->assertArrayNotHasKey($key, $ticked, $key.' in a cell is on no tick.');
            } else {
                $this->assertSame([$entry['row'].'/'.$entry['tick']], $ticked[$key] ?? [], $key.' is on its one tick.');
            }
        }
        foreach (array_keys($ticked) as $key) {
            $this->assertArrayHasKey($key, $catalogue['permissions'], $key.' on a tick is a permission of the catalogue.');
        }
    }

    public function test_every_verb_is_a_tick_or_a_minor_verb_in_a_cell_and_the_private_details_are_people_s_ticks(): void
    {
        $catalogue = $this->catalogue();
        $verbs = array_map(static fn (Verb $verb): string => $verb->value, Verb::cases());
        $places = [];
        foreach ($catalogue['permissions'] as $key => $entry) {
            if (isset($entry['row']) && in_array($entry['action'] ?? null, $verbs, true)) {
                $places[$entry['action']][isset($entry['tick']) ? 'tick' : 'cell'][] = $key;
            }
        }
        $this->assertNotSame([], $places);
        foreach ($places as $verb => $found) {
            $this->assertCount(1, $found, $verb.' is a tick or a minor verb in a cell, never both: '.json_encode($found));
        }
        foreach (self::PRIVATE_DETAILS as $key) {
            $entry = $catalogue['permissions'][$key];
            $this->assertSame('people', $entry['row'], $key);
            $this->assertArrayHasKey('tick', $entry, $key.' is a tick of People.');
            $this->assertArrayNotHasKey('column', $entry, $key.' is in no cell.');
        }
    }

    public function test_each_row_is_a_group_of_its_area_in_the_api_s_order(): void
    {
        $catalogue = $this->catalogue();
        $contract = $this->contract();
        $order = [];
        foreach ($contract['tags'] as $index => $tag) {
            $order[$tag['name']] = [$tag['x-area'] ?? null, $index];
        }
        $last = [];
        $areas = array_keys($catalogue['areas']);
        foreach ($catalogue['permissionRows'] as $row) {
            $this->assertArrayHasKey($row['group'], $order, $row['name'].'\'s group is a tag of the API.');
            [$area, $index] = $order[$row['group']];
            $this->assertSame($row['area'], $area, $row['name'].' is a group of its own area.');
            $at = array_search($row['area'], $areas, true);
            $this->assertGreaterThanOrEqual($last, [$at, $index], $row['name'].' stands in the order of the areas and of the API\'s groups.');
            $last = [$at, $index];
            foreach (array_keys($row['cells']) as $column) {
                $this->assertContains($column, self::COLUMNS, $row['name']);
            }
        }
    }

    public function test_each_starting_role_holds_the_cells_and_ticks_of_prm_3_s_table(): void
    {
        $table = $this->startingTable();
        $this->assertSame(array_keys(self::STARTING_COUNTS), array_keys($table));
        $held = [];
        foreach (StartingRoles::all() as $role) {
            $held[$role->name] = array_map(static fn (Permission $permission): string => $permission->value, $role->permissions);
        }
        foreach ($table as $name => [$count, $expected]) {
            sort($expected);
            $actual = $held[$name] ?? [];
            sort($actual);
            $this->assertSame(self::STARTING_COUNTS[$name], $count, $name.': the table\'s count.');
            $this->assertSame($expected, $actual, $name.' holds the cells and ticks of PRM-3\'s table.');
            $this->assertCount(self::STARTING_COUNTS[$name], $actual, $name);
            $this->assertContains('members.person.view', $actual, $name.' views people, their private details included.');
            $this->assertContains('members.referral.view', $actual, $name.' lists every referral.');
            $this->assertContains('members.personReferral.view', $actual, $name.' reads one person\'s referrals, so holds Referrals\' View whole.');
        }
        $this->assertSame([...self::NOT_RESOURCE_AND_ACTION], $held[StartingRoles::SYSTEM_ADMIN]);
    }

    public function test_every_operation_of_one_mine_key_names_the_people_the_catalogue_names_for_it(): void
    {
        $permissions = $this->catalogue()['permissions'];
        $checked = 0;
        foreach ($this->operations() as $operation) {
            $key = $operation['x-permission'] ?? null;
            if (! isset($operation['x-builtIn']) || ! is_string($key) || ! isset($permissions[$key])) {
                continue;
            }
            $parts = explode('.', $key);
            $twin = implode('.', [$parts[0], $parts[1], 'mine', ...array_slice($parts, 2)]);
            if (! isset($permissions[$twin])) {
                continue;
            }
            $checked++;
            $named = isset($operation['x-builtIn']['forEach']) ? [['forEach' => $operation['x-builtIn']['forEach']]] : $operation['x-builtIn']['for'];
            $catalogue = array_map(static fn (string|array $holder): string|array => is_array($holder) ? ['forEach' => $holder['forEach']] : $holder, $permissions[$twin]['builtInFor'] ?? []);
            if (! isset(PermissionCatalogue::FEWER_FOR[$operation['operationId']])) {
                $this->assertEqualsCanonicalizing($catalogue, $named, $operation['operationId'].' names the people of '.$twin.'.');

                continue;
            }
            // One of the few operations listed as built in for fewer of them names some, and not all.
            $this->assertSame([], array_values(array_filter($named, static fn (string|array $holder): bool => ! in_array($holder, $catalogue, true))), $operation['operationId'].' names only people of '.$twin.'.');
            $this->assertLessThan(count($catalogue), count($named), $operation['operationId'].' names fewer people than '.$twin.'.');
        }
        $this->assertGreaterThan(100, $checked);
    }

    public function test_no_tag_asks_permissions_of_an_area_but_its_own(): void
    {
        $areas = [];
        foreach ($this->contract()['tags'] as $tag) {
            $areas[$tag['name']] = $tag['x-area'];
        }
        foreach ($this->operations() as $operation) {
            $key = $operation['x-permission'] ?? null;
            if (! is_string($key) || $key === 'public' || in_array($key, self::NOT_RESOURCE_AND_ACTION, true)) {
                continue;
            }
            $this->assertSame($areas[$operation['tags'][0]], Permission::from($key)->area()->value, $operation['operationId'].' asks a permission of its tag\'s area.');
        }
    }

    public function test_no_operation_whose_path_names_no_record_is_open_to_a_relationship_but_for_the_caller_s_own_records(): void
    {
        $standing = ['goodStanding', 'signedIn'];
        foreach ($this->operations() as $operation) {
            if (! isset($operation['x-builtIn']['for']) || str_contains($operation['path'], '{')) {
                continue;
            }
            $relationships = array_diff($operation['x-builtIn']['for'], $standing);
            if ($relationships !== []) {
                $this->assertTrue((bool) ($operation['x-ownRecords'] ?? false), $operation['operationId'].' is open to '.implode(', ', $relationships).' on a path that names no record, so it is declared for the caller\'s own records.');
            }
        }
    }

    /**
     * Each starting role of PRM-3's table but the system admin, in the design as it stands: its count and the
     * permissions its cells and ticks give, read through the generated catalogue's rows.
     *
     * @return array<string, array{0: int, 1: list<string>}>
     */
    private function startingTable(): array
    {
        $catalogue = $this->catalogue();
        $areas = [];
        foreach ($catalogue['areas'] as $key => $area) {
            $areas[$area['title']] = $key;
        }
        $rows = [];
        foreach ($catalogue['permissionRows'] as $row) {
            $rows[$row['area'].' '.$row['title']] = $row;
        }
        $cells = [];
        foreach ($catalogue['permissions'] as $key => $entry) {
            if (isset($entry['row'], $entry['column'])) {
                $cells[$entry['row'].' '.$entry['column']][] = $key;
            }
        }
        $design = (string) file_get_contents(base_path('../docs/design.md'));
        $start = (int) strpos($design, '- **PRM-3 ');
        $text = substr($design, $start, (int) strpos($design, 'A Shop steward', $start) - $start);
        preg_match_all('/^  \*\*(.+?)\*\* \((\d+) permissions\)\n\n((?:  - .+\n)+)/m', $text, $roles, PREG_SET_ORDER);
        $table = [];
        foreach ($roles as [, $name, $count, $lines]) {
            $given = [];
            foreach (explode("\n", trim($lines)) as $line) {
                [$areaTitle, $segments] = explode(': ', substr(trim($line), 2), 2);
                $area = $areas[$areaTitle] ?? throw new \LogicException('PRM-3 names an area the catalogue does not have: '.$areaTitle);
                foreach (explode(' · ', $segments) as $segment) {
                    [$head, $ticks] = [...explode(' + ', $segment, 2), ''];
                    $rowTitle = trim($head);
                    $letters = '';
                    if (preg_match('/^(.*?) ((?:[VCED](?:½\[[^\]]*\])?)+)$/u', trim($head), $match) === 1) {
                        [, $rowTitle, $letters] = $match;
                    }
                    $row = $rows[$area.' '.$rowTitle] ?? throw new \LogicException('PRM-3 names a row the catalogue does not have: '.$area.' '.$rowTitle);
                    preg_match_all('/([VCED])(?:½\[([^\]]*)\])?/u', $letters, $parts, PREG_SET_ORDER);
                    foreach ($parts as $part) {
                        $column = self::COLUMNS[$part[1]];
                        $inCell = $cells[$row['name'].' '.$column] ?? throw new \LogicException('PRM-3 names an empty cell: '.$row['name'].' '.$column);
                        if (($part[2] ?? '') !== '') {
                            $named = array_map(static fn (string $short): string => $area.'.'.trim($short), explode(',', $part[2]));
                            $this->assertSame([], array_diff($named, $inCell), $name.': a half cell names permissions of its cell.');
                            $this->assertNotSame([], array_diff($inCell, $named), $name.': a half cell is held in part.');
                            $inCell = $named;
                        }
                        $given = [...$given, ...$inCell];
                    }
                    foreach ($ticks === '' ? [] : explode(', ', $ticks) as $label) {
                        $found = array_values(array_filter($row['ticks'], static fn (array $tick): bool => $tick['label'] === trim($label)));
                        $this->assertCount(1, $found, $name.': '.$row['title'].' has the tick '.$label.'.');
                        $given = [...$given, ...$found[0]['permissions']];
                    }
                }
            }
            $table[$name] = [(int) $count, array_values(array_unique($given))];
        }

        return $table;
    }

    /**
     * The catalogues of the committed contract.
     *
     * @return array<string, mixed>
     */
    private function catalogue(): array
    {
        return $this->contract()['x-catalogues'];
    }

    /**
     * The committed contract.
     *
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        return json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The API's own routes, as the path rule reads them.
     *
     * @return list<PathRoute>
     */
    private function apiRoutes(): array
    {
        $routes = [];
        foreach ($this->operations() as $operation) {
            $routes[] = new PathRoute(strtoupper($operation['method']), $operation['path'], $operation['operationId'], (bool) ($operation['x-firstParty'] ?? false), $operation['method'] === 'get' && str_contains((string) json_encode($operation['responses']['200'] ?? []), 'Page'));
        }

        return $routes;
    }

    /**
     * Every operation of the committed contract, with its method and its path after the API's prefix.
     *
     * @return list<array<string, mixed>>
     */
    private function operations(): array
    {
        $operations = [];
        foreach ($this->contract()['paths'] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                if (is_array($operation) && isset($operation['operationId'])) {
                    $operations[] = [...$operation, 'method' => $method, 'path' => substr((string) $path, strlen('/api/v1'))];
                }
            }
        }

        return $operations;
    }
}
