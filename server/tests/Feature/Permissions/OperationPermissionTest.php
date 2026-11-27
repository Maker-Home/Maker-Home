<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Support\Permissions\RoutePermission;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\HolderAsker;
use Tests\Support\Permissions\Holders\HolderWorldTestCase;
use Tests\Support\Roles\GivesPermissions;

/**
 * Each operation asks the permission it declares, and that one alone (docs/design.md PRM-1, API-10): read from
 * the contract, every operation that declares a permission is called on the sample set as a role that holds only
 * that permission, which passes the permission step, and as a role that holds every other permission of its area,
 * which is refused `permissionMissing` naming it; where the operation is built in for a relationship, every caller
 * passes its permission step, and that role is answered as a person who holds nothing. A custom method is refused
 * to a role that holds only its record's edit, since its permission is its verb, or, for a small verb that asks
 * a permission that already exists, that permission (a small verb that asks the edit is held by it). Each second
 * ask its world reaches (a line of `bodies.json` named `operation#what`) is held the same way: the operation's
 * permission with the one asked passes it, and with every other of that one's area is given the refusal its code
 * gives for it.
 *
 * It calls every operation of the API a few times on the whole sample set, so it is in the group slow.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class OperationPermissionTest extends HolderWorldTestCase
{
    use GivesPermissions;

    /**
     * The permission each second ask asks beside its operation's, by asker, with the
     * answer its code gives a caller without it: `permissionMissing` naming it, or the refusal of its own.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array SECOND_ASKS = [
        'addWebhookSubscription#personalData' => ['reports.reportRun.exportPersonalData', '422:exportPermissionNeeded'],
        'changeWebhookSubscription#personalData' => ['reports.reportRun.exportPersonalData', '422:exportPermissionNeeded'],
        'makeIntegrationKey#personalData' => ['reports.reportRun.exportPersonalData', '422:exportPermissionNeeded'],
        'sendBroadcastTest#toAnotherPerson' => ['messages.broadcast.send', '403:permissionMissing'],
    ];

    /**
     * The second asks that the world does not reach: the call is refused for another
     * reason before the second ask, whoever calls, so this test cannot hold them, and each operation's own
     * tests do.
     *
     * @var array<string, string>
     */
    private const array SECOND_ASKS_UNREACHED = [
        'changeMembershipPlan#refund' => 'a plan change is waiting on the world\'s membership',
        'changePerson#legalName' => 'the world\'s person is changed since the tag was read, or the name is locked',
        'changePerson#savedAge' => 'the world\'s person is changed since the tag was read, or the date of birth is on record',
        'listPersonRequirements#certifications' => 'its query is refused as malformed',
    ];

    /**
     * The relationships a role's own permissions make its holder stand in, so a role given every other
     * permission of an area may stand in them and is answered as one who does.
     */
    private const array MADE_BY_PERMISSIONS = ['agreementManager', 'certificationSteward', 'queueRole'];

    /**
     * The operations whose own decider answers more than the permission they declare, with why: a role given
     * only that permission is refused, and one given others may pass.
     *
     * @var array<string, string>
     */
    private const array OWN_DECIDER = [
        'setPersonCourseFields' => 'the one decider of a course\'s fields also asks that the caller teach the person through the course, and lets each field\'s own permission set it (R129, docs/design.md PRM-3)',
    ];

    /** @var ?array<string, string> The path's values of the operation asked where the world holds no record for its path. */
    private ?array $nowhere = null;

    /** @var array<string, string> The token of each caller made, by the permissions it holds. */
    private array $holders = [];

    public function test_each_operation_asks_the_permission_it_declares_and_no_other_of_its_area(): void
    {
        $askers = $this->world();
        $declared = $this->declared();
        $failures = [];
        $asked = 0;
        foreach ($askers as $asker) {
            if ($asker->type !== HolderAsker::OPERATION || ! isset($declared[$asker->operationId])) {
                continue;
            }
            $asked++;
            if (isset(self::OWN_DECIDER[$asker->operationId])) {
                continue;
            }
            $permission = Permission::from($declared[$asker->operationId]);
            $this->nowhere = null;
            $alone = $this->askAs($asker, $this->holding([$permission]));
            if ($alone['answer'] === '-') {
                // The permission step stands before the path's records are found, so a path the world holds no
                // record for is asked with ids nobody holds, and its answers are compared as any other's.
                $this->nowhere = array_fill_keys($asker->parameters(), 'NoRecord'.$asked);
                $alone = $this->askAs($asker, $this->holding([$permission]), $this->nowhere);
            }
            if ($this->refusedFor($alone, $permission)) {
                $failures[] = $asker->name.': a role holding only '.$permission->value.' is refused it';
            }
            $builtIn = $this->builtIn($asker->operationId);
            // An operation built in for a relationship lets every caller past its permission step, and answers
            // whoever stands in none as it answers a person who holds nothing.
            $refused = $builtIn === null ? null : $this->askAs($asker, $this->holding([]), $this->nowhere);
            $edit = $this->recordEdit($asker, $permission);
            if ($builtIn === null || array_intersect($builtIn, self::MADE_BY_PERMISSIONS) === []) {
                $others = $this->askAs($asker, $this->holding($this->allBut($permission, [])), $this->nowhere);
                // An operation that answers whoever lacks its permission as not found, as it answers a person who
                // holds nothing, hides the permission it asks: that role is held to that answer.
                $hidden = $refused === null && $others['answer'] === '404:notFound';
                if ($hidden) {
                    $refused = $this->askAs($asker, $this->holding([]), $this->nowhere);
                }
                if ($refused === null ? ! $this->refusedFor($others, $permission) : ($others['answer'] !== $refused['answer'] || ($hidden && $this->nowhere === null && $alone['answer'] === $refused['answer']))) {
                    $failures[] = $asker->name.': a role holding every other permission of its area is answered '.$others['answer'].' naming '.($others['permission'] ?? 'nothing').', not '.($refused['answer'] ?? 'refused '.$permission->value);
                }
                $byEdit = $edit === null ? null : $this->askAs($asker, $this->holding([$edit]), $this->nowhere);
                if ($byEdit !== null && ($refused === null ? ! $this->refusedFor($byEdit, $permission) : $byEdit['answer'] !== $refused['answer'])) {
                    $failures[] = $asker->name.': a role holding only '.$edit->value.' is answered '.$byEdit['answer'].', not as without its verb '.$permission->value;
                }
            }
        }

        $this->assertSame([], $failures);
        $this->assertSame(count($declared), $asked, 'Every operation that declares a permission is asked.');
    }

    public function test_each_second_ask_asks_its_permission_beside_its_operation_s(): void
    {
        $askers = $this->world();
        $declared = $this->declared();
        $failures = [];
        $asked = [];
        foreach ($askers as $asker) {
            if ($asker->type !== HolderAsker::SECOND_ASK || isset(self::SECOND_ASKS_UNREACHED[$asker->name])) {
                continue;
            }
            [$key, $refusal] = self::SECOND_ASKS[$asker->name] ?? throw new \LogicException('No permission is named for the second ask '.$asker->name.'.');
            $asked[] = $asker->name;
            $second = Permission::from($key);
            $this->assertContains($second->value, $this->alsoAsks($asker->operationId), $asker->name.' declares the permission it asks a second time.');
            $permission = Permission::from($declared[$asker->operationId]);
            // A key's maker holds what the key is given.
            $beside = $asker->name === 'makeIntegrationKey#personalData' ? [Permission::MembersPersonView] : [];
            $both = $this->askAs($asker, $this->holding([$permission, $second, ...$beside]));
            if ($both['answer'] === $refusal || $this->refusedFor($both, $permission)) {
                $failures[] = $asker->name.': a role holding '.$permission->value.' and '.$second->value.' is answered '.$both['answer'];
            }
            $without = $this->askAs($asker, $this->holding($this->allBut($second, [$permission, ...$beside])));
            if ($without['answer'] !== $refusal || ($refusal === '403:permissionMissing' && $without['permission'] !== $second->value)) {
                $failures[] = $asker->name.': a role holding '.$permission->value.' and every other permission of its second ask\'s area is answered '.$without['answer'].' naming '.($without['permission'] ?? 'nothing').', not '.$refusal;
            }
        }

        $this->assertSame([], $failures);
        $this->assertEqualsCanonicalizing(array_keys(self::SECOND_ASKS), $asked);
    }

    /**
     * The permission each operation declares, by operation, where it declares one a role can be given: not
     * public, not built in alone, and not an operation of the first-party sign-in pages, which every caller
     * made here (each holds an API token) is refused before its permission.
     *
     * @return array<string, string>
     */
    private function declared(): array
    {
        $found = [];
        foreach ((array) $this->contract()['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (! is_array($operation) || ! is_string($operation['x-permission'] ?? null) || $operation['x-permission'] === 'public' || ($operation['x-firstParty'] ?? false) !== false) {
                    continue;
                }
                $found[(string) $operation['operationId']] = $operation['x-permission'];
            }
        }

        return $found;
    }

    /**
     * The people an operation is built in for, by name, or null where it is built in for nobody.
     *
     * @param  string  $operationId  The operation.
     * @return ?list<string>
     */
    private function builtIn(string $operationId): ?array
    {
        foreach ((array) $this->contract()['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId && is_array($operation['x-builtIn'] ?? null)) {
                    $builtIn = $operation['x-builtIn'];

                    return array_values(array_map('strval', isset($builtIn['forEach']) ? array_values((array) $builtIn['forEach']) : (array) ($builtIn['for'] ?? [])));
                }
            }
        }

        return null;
    }

    /**
     * The permissions an operation declares its own code asks a second time.
     *
     * @param  string  $operationId  The operation.
     * @return list<string>
     */
    private function alsoAsks(string $operationId): array
    {
        foreach ((array) $this->contract()['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
                    return array_values(array_map('strval', (array) ($operation['x-alsoAsks'] ?? [])));
                }
            }
        }

        return [];
    }

    /**
     * Whether an answer is the refusal that a permission is missing, naming that permission.
     *
     * @param  array{answer: string, permission: ?string}  $answer  The answer.
     * @param  Permission  $permission  The permission.
     */
    private function refusedFor(array $answer, Permission $permission): bool
    {
        return $answer['answer'] === '403:permissionMissing' && $answer['permission'] === $permission->value;
    }

    /**
     * Every permission a role can be given of a permission's area but that one, with others beside.
     *
     * @param  Permission  $permission  The permission left out.
     * @param  list<Permission>  $beside  The permissions held beside.
     * @return list<Permission>
     */
    private function allBut(Permission $permission, array $beside): array
    {
        $others = self::everyPermissionOf([$permission->area()], [$permission]);
        if ($permission === Permission::SystemGlobalAdmin) {
            // All permissions stands for every permission of every area, so every other one is held.
            $others = self::everyPermissionARoleCanBeGiven();
        }

        $held = [];
        foreach ([...$beside, ...$others] as $one) {
            $held[$one->value] = $one;
        }

        return array_values($held);
    }

    /**
     * The edit of the record a custom method acts on, where the operation is one and the catalogue has it.
     *
     * @param  HolderAsker  $asker  The operation.
     * @param  Permission  $permission  Its permission.
     */
    private function recordEdit(HolderAsker $asker, Permission $permission): ?Permission
    {
        if (RoutePermission::verbOf($asker->method, substr($asker->path, strlen('/api/v1'))) === null || $permission->resource() === null) {
            return null;
        }
        $edit = Permission::tryFrom($permission->area()->value.'.'.$permission->resource().'.edit');

        return $edit === $permission ? null : $edit;
    }

    /**
     * The token of a fresh person whose one role holds exactly these permissions, made once for each list.
     *
     * @param  list<Permission>  $permissions  The permissions.
     */
    private function holding(array $permissions): string
    {
        $keys = array_map(static fn (Permission $permission): string => $permission->value, $permissions);
        sort($keys);

        return $this->holders[implode(',', $keys)] ??= $this->callers()->holding($keys);
    }
}
