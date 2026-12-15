<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Catalogue\Permission;
use App\Support\Permissions\RoutePermission;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\HolderAsker;
use Tests\Support\Permissions\Holders\HolderWorldTestCase;
use Tests\Support\Roles\GrantsPermissions;

/**
 * Every mention in every answer is the standard reference, given by the record that mentions it (docs/design.md
 * API-1, SEC-10), walked over every read of the contract through the real stack.
 *
 * A caller signed in: every read whose answer holds a reference is asked by a caller who holds every permission a
 * role can be given, and again, for each type of record it mentions, by a caller who holds all of them but those
 * that read that type, its own read operation's permission and that permission's mine twin. Where the second is
 * answered the read, each reference of that type the first was given is given to it too: a mention is never held
 * back by the permission to read what it names, in a resource or in an operation's own code.
 *
 * A caller not signed in: every public read is asked with no credential, and its answer names no person and no
 * integration key, as before references were one shape.
 *
 * A read a walk cannot ask fails it, unless the table of reads the world cannot ask names it with why ({@see self::NOT_ASKED}); a caller refused a read whole is
 * a fault, unless the permission it lacks is the one that reads the type, which the read itself asks.
 *
 * It loads the whole sample set and asks every read a few times, so it is in the group slow. It holds a rule over
 * the whole contract, so it is in the group rules, which `mh test rules` runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class MentionWalkTest extends HolderWorldTestCase
{
    use GrantsPermissions;

    /** Where the contract names the reference's shape. */
    private const string REFERENCE = '#/components/schemas/reference';

    /**
     * The reads the world cannot ask, each with why. Every other read a walk cannot ask fails it.
     *
     * @var array<string, string>
     */
    private const array NOT_ASKED = [
        'readPersonImportRefresh' => 'The sample set imports nothing from the old system, so no person has an import to refresh.',
        'readImportRun' => 'The sample set runs no import, so there is no import run to read.',
        'readSignatureRequest' => 'A signature request is read by its link\'s secret, which the world does not keep.',
        'readDocumentVersion' => 'The world chooses no version of a document for everyone to read.',
        'readMembershipInvitation' => 'An invitation is read by the token of its emailed link alone, which the world does not keep.',
        'readSessionScheduling' => 'A person\'s own scheduling of classes, read on their own record alone: the admin is refused it on the world\'s person.',
        'listTasks' => 'A task list is read by the roles it is given to, which the walk\'s admin, made of permissions, does not stand in.',
        'readWalkInCode' => 'A walk-in code is read by its secret, which the world does not keep.',
        'readCurrentIntegrationKey' => 'It reads the calling key, and the walk calls as a person and with no credential.',
        'readReimbursementRequest' => 'A reimbursement request is made with its receipt, a file, and no store of files is in use in the world, so the sample set makes none.',
        'readAccountingPosting' => 'The sample set names no accounting plugin, so nothing is posted to the books and there is no posting to read.',
        'readProgram' => 'The program the world chooses is for members, which a caller not signed in is refused; the list of programs, asked too, gives such a caller the programs for everyone.',
    ];

    /** The types a caller not signed in is never given a reference to. */
    private const array NEVER_TO_NOBODY = ['person', 'integrationKey'];

    public function test_a_reference_is_given_to_a_caller_who_does_not_read_what_it_names(): void
    {
        $askers = $this->readAskers();
        $every = array_map(static fn (Permission $permission): string => $permission->value, self::everyPermissionARoleCanBeGranted());
        $admin = $this->callers()->holding($every);
        $tokens = [];
        $wrong = [];
        $asked = 0;
        $unasked = [];
        foreach ($askers as $operationId => [$asker, $references]) {
            if ($asker === null) {
                $unasked[] = $operationId.': the world has no asker of it';

                continue;
            }
            $values = $this->chosen($asker);
            if ($values === null) {
                $unasked[] = $operationId.': the world holds no record for its path';

                continue;
            }
            $first = $this->answerAs($asker, $admin, $values)['answer'];
            if (! str_starts_with($first, '200')) {
                $unasked[] = $operationId.': the admin is answered '.$first;

                continue;
            }
            $given = $this->lastAnswer();
            foreach (array_unique(array_values($references)) as $type) {
                $readKeys = $this->readKeysOf($type);
                $patterns = array_keys(array_filter($references, static fn (string $mentioned): bool => $mentioned === $type));
                // A type no permission reads is given to whoever reads what mentions it, so there is nothing to withhold.
                if ($readKeys === []) {
                    continue;
                }
                // A read the world calls whose answer there mentions nothing of this type has nothing to withhold.
                if (array_sum(self::countsOf($given, $patterns)) === 0) {
                    continue;
                }
                $tokens[$type] ??= $this->callers()->holding(array_values(array_diff($every, $readKeys)));
                $second = $this->answerAs($asker, $tokens[$type], $values);
                if (! str_starts_with($second['answer'], '200')) {
                    // A read whose own permission is the one that reads the type it mentions is refused whole without it.
                    if ($second['answer'] !== '403:permissionMissing' || ! in_array($second['error']['permission'] ?? null, $readKeys, true)) {
                        $wrong[] = $operationId.' | '.$type.' | refused '.$second['answer'].' without reading '.$type;
                    }

                    continue;
                }
                $asked++;
                $answered = $this->lastAnswer();
                // A row the second caller is not given at all is the list's own rule; a row given must name all it names to everyone.
                $rows = self::rowsOf($answered);
                foreach ($patterns as $pattern) {
                    $missing = array_diff(array_filter(self::mentions($given, $pattern), static fn (string $mention): bool => isset($rows[explode('|', $mention)[0]])), self::mentions($answered, $pattern));
                    if ($missing !== []) {
                        $wrong[] = $operationId.' | '.$pattern.' | '.$type.' | '.count($missing).' left out without reading '.$type;
                    }
                }
            }
        }

        $this->assertGreaterThan(30, $asked, 'The reads that mention records were asked.');
        $this->assertSame([], $wrong, 'Each mention held back from a caller who does not read the type it names: operation | field | type | counts.');
        $this->assertEveryReadAsked($unasked);
    }

    public function test_a_caller_not_signed_in_is_given_no_person_and_no_key(): void
    {
        $unasked = [];
        $wrong = [];
        $asked = 0;
        foreach ($this->readAskers() as $operationId => [$asker, $references]) {
            if (($this->contractOperations()[$operationId]['x-permission'] ?? null) !== 'public') {
                continue;
            }
            $values = $asker === null ? null : $this->chosen($asker);
            if ($asker === null || $values === null) {
                $unasked[] = $operationId.': the world holds no record for its path';

                continue;
            }
            $answer = $this->answerAs($asker, 'none', $values, null, ['Authorization'])['answer'];
            if (! str_starts_with($answer, '200')) {
                $unasked[] = $operationId.': a caller not signed in is answered '.$answer;

                continue;
            }
            $asked++;
            $patterns = array_keys(array_filter($references, static fn (string $type): bool => in_array($type, self::NEVER_TO_NOBODY, true)));
            foreach (self::countsOf($this->lastAnswer(), $patterns) as $pattern => $count) {
                if ($count > 0) {
                    $wrong[] = $operationId.' | '.$pattern.' | '.$references[$pattern];
                }
            }
        }

        $this->assertGreaterThan(3, $asked, 'The public reads were asked.');
        $this->assertSame([], $wrong, 'Each person or key named to a caller not signed in: operation | field | type.');
        $this->assertEveryReadAsked($unasked);
    }

    /**
     * Fail every read a walk could not ask that the table of reads the world cannot ask does not name.
     *
     * @param  list<string>  $unasked  Each read not asked, as `operationId: why`.
     */
    private function assertEveryReadAsked(array $unasked): void
    {
        $left = array_values(array_filter($unasked, static fn (string $line): bool => ! isset(self::NOT_ASKED[explode(':', $line)[0]])));
        $this->assertSame([], $left, 'Each read the world could not ask, which the table of reads it cannot ask does not name.');
    }

    /**
     * Every read of the contract whose answer holds a reference, by its operation's id: its asker, null where the
     * world has none, and each field of
     * its answer that holds a reference, by its full path with `*` for an item of a list, to the type it names.
     *
     * @return array<string, array{0: ?HolderAsker, 1: array<string, string>}>
     */
    private function readAskers(): array
    {
        $askers = [];
        foreach ($this->world() as $asker) {
            if ($asker->type === HolderAsker::OPERATION && $asker->method === 'GET') {
                $askers[$asker->operationId] = $asker;
            }
        }
        $components = (array) ($this->contract()['components']['schemas'] ?? []);
        $found = [];
        foreach ($this->contractOperations() as $operationId => $operation) {
            $schema = $operation['responses']['200']['content']['application/json']['schema'] ?? null;
            if (($operation['_method'] ?? '') !== 'GET' || ! is_array($schema)) {
                continue;
            }
            // The world asks no public operation, which anyone may call: its asker is made here.
            $asker = $askers[$operationId] ?? (($operation['x-permission'] ?? null) === 'public' ? new HolderAsker($operationId, $operationId, 'GET', (string) $operation['_path'], false, HolderAsker::OPERATION, '', null) : null);
            $references = self::references($schema, '', $components, []);
            if ($references !== []) {
                $found[$operationId] = [$asker, $references];
            }
        }

        return $found;
    }

    /**
     * The permissions that read a type of record: its read operation's permission and that permission's mine twin;
     * none where the type has no read operation of its own or it is public.
     *
     * @param  string  $type  The type, as `x-references` names it: `tool`.
     * @return list<string>
     */
    private function readKeysOf(string $type): array
    {
        $permission = $this->contractOperations()['read'.ucfirst($type)]['x-permission'] ?? null;
        if (! is_string($permission) || $permission === 'public' || Permission::tryFrom($permission) === null) {
            return [];
        }
        $mine = RoutePermission::mineKeyOf($permission);

        return Permission::tryFrom($mine) === null ? [$permission] : [$permission, $mine];
    }

    /**
     * Each field of a schema that holds a reference, by its full path with `*` for an item of a list, to the type
     * it names.
     *
     * @param  array<array-key, mixed>  $schema  The schema, decoded.
     * @param  string  $path  The path above it.
     * @param  array<array-key, mixed>  $components  The contract's named shapes.
     * @param  list<string>  $seen  The shapes already followed down this path.
     * @return array<string, string>
     */
    private static function references(array $schema, string $path, array $components, array $seen): array
    {
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $name = substr($ref, (int) strrpos($ref, '/') + 1);

            return $ref === self::REFERENCE || in_array($name, $seen, true) || ! is_array($components[$name] ?? null) ? [] : self::references($components[$name], $path, $components, [...$seen, $name]);
        }
        if (is_string($schema['x-references'] ?? null)) {
            // A reference in a private class of the record's owner, what admins record of them, is a fact of the
            // owner's, which the class still guards (SEC-10); every other is a mention.
            return isset($schema['x-visibility']) ? [] : [$path => $schema['x-references']];
        }
        $found = [];
        foreach (['allOf', 'oneOf', 'anyOf'] as $joined) {
            foreach ((array) ($schema[$joined] ?? []) as $part) {
                $found = [...$found, ...(is_array($part) ? self::references($part, $path, $components, $seen) : [])];
            }
        }
        if (is_array($schema['items'] ?? null)) {
            $items = $schema['items'];
            $found = is_string($items['x-references'] ?? null) ? [...$found, $path.'.*' => $items['x-references']] : [...$found, ...self::references($items, $path.'.*', $components, $seen)];
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $found = [...$found, ...(is_array($property) ? self::references($property, ($path === '' ? '' : $path.'.').$name, $components, $seen) : [])];
        }

        return $found;
    }

    /**
     * The rows of an answer, by their ids: each item of its list, or the answer itself, keyed `''` where it is one
     * record.
     *
     * @param  array<array-key, mixed>  $answer  The answer, decoded.
     * @return array<string, true>
     */
    private static function rowsOf(array $answer): array
    {
        if (! is_array($answer['items'] ?? null)) {
            return ['' => true];
        }
        $rows = [];
        foreach ($answer['items'] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $rows[$item['id']] = true;
            }
        }

        return $rows;
    }

    /**
     * Each reference an answer gives at a path, as the id of the list's row it is in (`''` for an answer of one
     * record) and the reference's own id.
     *
     * @param  array<array-key, mixed>  $answer  The answer, decoded.
     * @param  string  $pattern  The path, `*` for every item of a list.
     * @return list<string>
     */
    private static function mentions(array $answer, string $pattern): array
    {
        if (! str_starts_with($pattern, 'items.*') || ! is_array($answer['items'] ?? null)) {
            return array_map(static fn (string $id): string => '|'.$id, self::idsAt($answer, explode('.', $pattern)));
        }
        $rest = substr($pattern, strlen('items.*.'));
        $found = [];
        foreach ($answer['items'] as $item) {
            $row = is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : '';
            foreach (self::idsAt($item, $rest === '' ? [] : explode('.', $rest)) as $id) {
                $found[] = $row.'|'.$id;
            }
        }

        return $found;
    }

    /**
     * The id of each reference a part of an answer gives down a path.
     *
     * @param  array<mixed>|string|int|float|bool|null  $value  The part: an object or a list, or a value where the path ends early.
     * @param  list<string>  $path  The keys still to go down, `*` for every item of a list.
     * @return list<string>
     */
    private static function idsAt(array|string|int|float|bool|null $value, array $path): array
    {
        if ($path === []) {
            return is_array($value) && is_string($value['id'] ?? null) ? [$value['id']] : [];
        }
        if (! is_array($value)) {
            return [];
        }
        $key = array_shift($path);
        if ($key === '*') {
            return array_merge([], ...array_map(static fn (array|string|int|float|bool|null $item): array => self::idsAt($item, $path), array_is_list($value) ? $value : []));
        }

        return array_key_exists($key, $value) ? self::idsAt($value[$key], $path) : [];
    }

    /**
     * How many references an answer gives at each path: a value with an id there.
     *
     * @param  array<array-key, mixed>  $answer  The answer, decoded.
     * @param  list<string>  $patterns  The paths, `*` for an item of a list.
     * @return array<string, int>
     */
    private static function countsOf(array $answer, array $patterns): array
    {
        $counts = [];
        foreach ($patterns as $pattern) {
            $counts[$pattern] = self::countAt($answer, explode('.', $pattern));
        }

        return $counts;
    }

    /**
     * How many references a part of an answer gives down a path.
     *
     * @param  array<mixed>|string|int|float|bool|null  $value  The part: an object or a list, or a value where the path ends early.
     * @param  list<string>  $path  The keys still to go down, `*` for every item of a list.
     */
    private static function countAt(array|string|int|float|bool|null $value, array $path): int
    {
        if ($path === []) {
            return is_array($value) && is_string($value['id'] ?? null) ? 1 : 0;
        }
        if (! is_array($value)) {
            return 0;
        }
        $key = array_shift($path);
        if ($key === '*') {
            return array_sum(array_map(static fn (array|string|int|float|bool|null $item): int => self::countAt($item, $path), array_is_list($value) ? $value : []));
        }

        return array_key_exists($key, $value) ? self::countAt($value[$key], $path) : 0;
    }
}
