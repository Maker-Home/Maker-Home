<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\PathRecords;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\HolderAsker;
use Tests\Support\Permissions\Holders\HolderWorldTestCase;
use Tests\Support\Roles\GrantsPermissions;
use Tests\Unit\Api\PathPersonClassesDeclaredTest;

/**
 * An operation about a person asks no class of that person it does not declare, wherever its code asks it
 * (docs/design.md SEC-10, R129): the step that resolves the path judges an id of none by the keys the operation
 * declares and the key that shows each class it declares (`x-namesPerson`), so a class asked anywhere else, by the
 * controller or through a service, is asked of a person who exists and not of an id of none, and a caller who does
 * not hold it tells the two apart. {@see PathPersonClassesDeclaredTest} reads the controllers' text; this test asks
 * the server, and so holds a class asked through a service as well.
 *
 * Every operation of the contract that declares the classes of its person and a permission a role is given, and
 * whose path names a record, is asked on the world's records by a fresh person whose one role holds exactly what
 * the operation declares: its permission, the keys its own code asks a second time (`x-alsoAsks`) that a role can
 * be given, and the key that shows each class it declares. Where that caller is refused for the world's record
 * (401, 403 or `404:notFound`), it is refused alike, status, code and body but for the request's id, for an id of
 * none in place of each record the path names: a refusal that differs is the code asking what the operation does
 * not declare.
 *
 * An operation that names its person by its body, and one the world holds no record for, is not failed: the last
 * test is skipped, naming it.
 *
 * It loads the whole sample set and asks every such operation a few times, so it is in the group slow.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class PathPersonClassesAskedTest extends HolderWorldTestCase
{
    use GrantsPermissions;

    /** @var array<string, string> The token of each caller made, by the permissions it holds. */
    private array $holders = [];

    /**
     * @return list<string> Each operation not asked, with why.
     */
    public function test_a_caller_holding_what_an_operation_declares_is_refused_a_person_only_as_an_id_of_none(): array
    {
        $askers = [];
        foreach ($this->world() as $asker) {
            if ($asker->type === HolderAsker::OPERATION) {
                $askers[$asker->operationId] = $asker;
            }
        }
        $records = $this->app->make(PathRecords::class);
        $givable = array_map(static fn (Permission $permission): string => $permission->value, self::everyPermissionARoleCanBeGranted());
        $unasked = [];
        $wrong = [];
        $asked = 0;
        foreach ($this->contractOperations() as $operationId => $operation) {
            $permission = $operation['x-permission'] ?? null;
            if (! isset($operation['x-namesPerson']) || ! in_array($permission, $givable, true) || ($operation['x-firstParty'] ?? false) === true) {
                continue;
            }
            $asker = $askers[$operationId] ?? null;
            if ($asker === null) {
                // Every operation is an asker, unless `MH_HOLDERS_ONLY` names some alone.
                $this->assertNotFalse(getenv('MH_HOLDERS_ONLY'), "The operation {$operationId} is no asker.");

                continue;
            }
            $named = array_values(array_filter($asker->parameters(), $records->has(...)));
            if ($named === []) {
                $unasked[] = $operationId.': its path names no record, so its person is named by its body';

                continue;
            }
            $values = $this->chosen($asker);
            if ($values === null) {
                $unasked[] = $operationId.': the world holds no record for its path';

                continue;
            }
            $asked++;
            $keys = [(string) $permission, ...array_map('strval', (array) ($operation['x-alsoAsks'] ?? []))];
            foreach ((array) $operation['x-namesPerson'] as $class) {
                $keys[] = VisibilityClass::from((string) $class)->getVisibilityPermission()->value;
            }
            $token = $this->holding(array_values(array_intersect(array_unique($keys), $givable)));
            $record = $this->answerAs($asker, $token, $values);
            if (preg_match('/^(40[13]|404:notFound)/', $record['answer']) !== 1) {
                continue;
            }
            foreach ($named as $parameter) {
                $none = $this->answerAs($asker, $token, [...$values, $parameter => self::noRecord($parameter)]);
                if ($record['answer'] !== $none['answer'] || self::withoutRequestId($record['error']) !== self::withoutRequestId($none['error'])) {
                    $wrong[] = $operationId.' | '.$parameter.' | record '.$record['answer'].' naming '.(is_string($record['error']['permission'] ?? null) ? $record['error']['permission'] : 'nothing').' | none '.$none['answer'];
                }
            }
        }

        $this->assertGreaterThan(100, $asked, 'The operations about a person were found.');
        $this->assertSame([], $wrong, 'Each operation that refuses a caller holding what it declares otherwise for a person than for an id of none: operation | parameter | record | none.');

        return [...$unasked, ...$this->uncalled];
    }

    /**
     * @param  list<string>  $unasked  Each operation not asked, with why.
     */
    #[Depends('test_a_caller_holding_what_an_operation_declares_is_refused_a_person_only_as_an_id_of_none')]
    public function test_every_operation_about_a_person_had_a_record_to_be_asked_about(array $unasked): void
    {
        if ($unasked !== []) {
            $this->markTestSkipped(count($unasked)." operations were not asked, so the rule is not proven for them:\n".implode("\n", $unasked));
        }
        $this->assertSame([], $unasked);
    }

    /**
     * The token of a fresh person whose one role holds exactly these permissions, made once for each list.
     *
     * @param  list<string>  $keys  The permissions, by key.
     */
    private function holding(array $keys): string
    {
        sort($keys);

        return $this->holders[implode(',', $keys)] ??= $this->callers()->holding($keys);
    }
}
