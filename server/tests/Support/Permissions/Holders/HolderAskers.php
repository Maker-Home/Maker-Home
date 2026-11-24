<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

/**
 * The askers of the table of holders, read from the contract of the code the table runs against: each
 * operation that asks a permission, each second ask an operation's own code makes (a line of `bodies.json`
 * named `<operationId>#<what>`), each include of a read, each field the contract shows with a permission,
 * and each visibility class, by one field of it on a person's read.
 *
 * An asker is named by the operation id it has once the permissions overhaul has landed. Seven of those ids
 * differ from the ids of the code before it: {@see self::TODAY} maps each to the operation it is called as on
 * that code, and nothing else here names an old operation.
 */
final readonly class HolderAskers
{
    /**
     * The operations whose id changes, the id after to the id before. The two that become two are each
     * called on the code before as the one they came from, with the body of their half.
     *
     * @var array<string, string>
     */
    public const array TODAY = [
        'startHardwareDemonstration' => 'setHardwareDemonstration',
        'endHardwareDemonstration' => 'clearHardwareDemonstration',
        'installHardwareRelease' => 'setHardwareRelease',
        'switchMembershipBiller' => 'setMembershipBiller',
        'switchRecurringItemBiller' => 'setRecurringItemBiller',
        'acceptMembershipInvitation' => 'setMembershipInvitationResponse',
        'declineMembershipInvitation' => 'setMembershipInvitationResponse',
        'enablePlugin' => 'changePluginState',
        'disablePlugin' => 'changePluginState',
        'createInvoiceAdjustment' => 'adjustInvoice',
    ];

    /** The methods of an operation in the contract. */
    private const array METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /**
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  array<string, array<string, mixed>>  $bodies  The bodies of `bodies.json`, by asker.
     */
    public function __construct(
        private array $contract,
        private array $bodies,
    ) {}

    /**
     * Every asker, sorted by name.
     *
     * @return list<HolderAsker>
     */
    public function all(): array
    {
        $operations = $this->operations();
        $askers = [];
        foreach ($operations as $name => $operation) {
            if ($operation['permission'] === 'public') {
                continue;
            }
            $askers[] = $this->asker($name, $name, $operation, HolderAsker::OPERATION, '');
            foreach (array_keys($operation['includes']) as $include) {
                $askers[] = $this->asker($name.'#include='.$include, $name, $operation, HolderAsker::INCLUDE, $include);
            }
        }
        foreach (array_keys($this->bodies) as $name) {
            $base = explode('#', $name, 2)[0];
            if (str_contains($name, '#') && ! str_starts_with(substr($name, strlen($base) + 1), 'include=') && isset($operations[$base])) {
                $askers[] = $this->asker($name, $base, $operations[$base], HolderAsker::SECOND_ASK, '');
            }
        }
        foreach ($this->shownFields($operations) as $name => [$operation, $field]) {
            $askers[] = $this->asker($name, $operation, $operations[$operation], HolderAsker::FIELD, $field);
        }
        if (isset($operations['readPerson'])) {
            foreach ($this->visibilityFields() as $class => $field) {
                $askers[] = $this->asker('visibility:'.$class, 'readPerson', $operations['readPerson'], HolderAsker::FIELD, $field);
            }
        }
        usort($askers, static fn (HolderAsker $a, HolderAsker $b): int => strcmp($a->name, $b->name));

        return $askers;
    }

    /**
     * Every operation of the contract by the id it has after the overhaul: an id of the code before that
     * {@see self::TODAY} maps from is given each id after it maps from, and is not given by its own.
     *
     * @return array<string, array{method: string, path: string, permission: string, ifMatch: bool, includes: array<string, mixed>, responses: array<string, mixed>}>
     */
    public function operations(): array
    {
        $found = [];
        foreach ((array) $this->contract['paths'] as $path => $item) {
            foreach ((array) $item as $method => $operation) {
                if (! in_array($method, self::METHODS, true) || ! is_array($operation)) {
                    continue;
                }
                $found[(string) $operation['operationId']] = [
                    'method' => strtoupper($method),
                    'path' => (string) $path,
                    'permission' => (string) ($operation['x-permission'] ?? (isset($operation['x-builtIn']) ? 'builtIn' : 'public')),
                    'ifMatch' => isset($operation['x-ifMatch']),
                    'includes' => (array) ($operation['x-includable'] ?? []),
                    'responses' => (array) ($operation['responses'] ?? []),
                ];
            }
        }
        foreach (self::TODAY as $after => $today) {
            if (! isset($found[$after]) && isset($found[$today])) {
                $found[$after] = $found[$today];
            }
        }
        foreach (array_unique(self::TODAY) as $today) {
            unset($found[$today]);
        }

        return $found;
    }

    /**
     * One asker.
     *
     * @param  string  $name  The asker's name.
     * @param  string  $operationId  The operation it calls, by its id after.
     * @param  array{method: string, path: string, permission: string, ifMatch: bool, includes: array<string, mixed>, responses: array<string, mixed>}  $operation  The operation.
     * @param  string  $type  What it asks: one of {@see HolderAsker}'s types.
     * @param  string  $what  The include or the field it reads.
     */
    private function asker(string $name, string $operationId, array $operation, string $type, string $what): HolderAsker
    {
        $body = $this->bodies[$name] ?? ($type === HolderAsker::OPERATION || $type === HolderAsker::SECOND_ASK ? null : ($this->bodies[$operationId] ?? null));

        return new HolderAsker($name, $operationId, $operation['method'], $operation['path'], $operation['ifMatch'], $type, $what, $body);
    }

    /**
     * Each field the contract shows with a permission, by its schema and name, with the first read by
     * operation id whose answer of success holds it.
     *
     * @param  array<string, array{method: string, path: string, permission: string, ifMatch: bool, includes: array<string, mixed>, responses: array<string, mixed>}>  $operations  The operations.
     * @return array<string, array{0: string, 1: string}>
     */
    private function shownFields(array $operations): array
    {
        $marked = [];
        foreach ((array) ($this->contract['components']['schemas'] ?? []) as $schema => $definition) {
            foreach ((array) ($definition['properties'] ?? []) as $field => $property) {
                if (is_array($property) && isset($property['x-shownWith'])) {
                    $marked[(string) $schema][] = (string) $field;
                }
            }
        }
        ksort($operations);
        $found = [];
        foreach ($operations as $id => $operation) {
            if ($operation['method'] !== 'GET' || $operation['permission'] === 'public') {
                continue;
            }
            $schemas = [];
            foreach ($operation['responses'] as $status => $response) {
                if (str_starts_with((string) $status, '2')) {
                    $this->schemasIn($response, $schemas);
                }
            }
            foreach (array_keys($schemas) as $schema) {
                foreach ($marked[$schema] ?? [] as $field) {
                    $found['field:'.$schema.'.'.$field] ??= [$id, $field];
                }
            }
        }

        return $found;
    }

    /**
     * Each visibility class a person's read shows, by the first field of it.
     *
     * @return array<string, string>
     */
    private function visibilityFields(): array
    {
        $found = [];
        foreach ((array) ($this->contract['components']['schemas']['person']['properties'] ?? []) as $field => $property) {
            if (is_array($property) && isset($property['x-visibility'])) {
                $found[(string) $property['x-visibility']] ??= (string) $field;
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * Gather every schema a part of the contract refers to, following each reference once.
     *
     * @param  array<mixed>|string|int|float|bool|null  $node  The part.
     * @param  array<string, true>  $schemas  The schemas found, by name.
     */
    private function schemasIn(array|string|int|float|bool|null $node, array &$schemas): void
    {
        if (! is_array($node)) {
            return;
        }
        if (isset($node['$ref']) && is_string($node['$ref'])) {
            $parts = explode('/', $node['$ref']);
            $name = (string) end($parts);
            if ($parts[2] === 'schemas' && ! isset($schemas[$name])) {
                $schemas[$name] = true;
                $this->schemasIn($this->contract['components']['schemas'][$name] ?? null, $schemas);
            } elseif ($parts[2] !== 'schemas') {
                $this->schemasIn($this->contract['components'][$parts[2]][$name] ?? null, $schemas);
            }

            return;
        }
        foreach ($node as $child) {
            $this->schemasIn($child, $schemas);
        }
    }
}
