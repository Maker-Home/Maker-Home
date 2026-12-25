<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Contracts\NamedReadPathRecordResource;
use App\Contracts\ShapedPathRecordResource;
use App\Http\Middleware\RequireIfMatch;
use App\Support\Api\PathRecords;
use App\Support\Contract\SchemaRegistry;

/**
 * The read that gives the tag a write takes, written into the write's `x-ifMatch` as `readOperationId`
 * (API-26): the operation a client calls to draw the version it then sends.
 *
 * A record whose answer names its read ({@see NamedReadPathRecordResource}) gives that read. Any other is
 * found from the class its answer makes, the first of its shapes for a record given in several: the
 * GET that answers that class, or, where none does, the list whose row is that class. Where two reads answer
 * it, or two lists and no read, the record's answer must say which, and where nothing answers it the
 * generator stops. A contract of some routes on purpose leaves out a read that is not among them.
 */
final readonly class TagReads
{
    /** The key of `x-ifMatch` that names the read. */
    public const string READ = 'readOperationId';

    /**
     * @param  PathRecords  $paths  The answer of each record a write's tag is of.
     */
    public function __construct(private PathRecords $paths) {}

    /**
     * The operations with each tag's read written into `x-ifMatch`, and the problems found doing it.
     *
     * @param  list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>  $described  The operations.
     * @param  SchemaRegistry  $registry  The named schemas, the pages among them.
     * @param  bool  $whole  Whether the operations are every operation, so a read not among them is a problem.
     * @return array{0: list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>, 1: list<string>}
     */
    public function written(array $described, SchemaRegistry $registry, bool $whole): array
    {
        $gets = [];
        $reads = [];
        $lists = [];
        foreach ($described as $operation) {
            if ($operation['method'] !== 'get') {
                continue;
            }
            $gets[$operation['operationId']] = true;
            $answer = self::schemaName($operation['operation']['responses']['200']['content']['application/json']['schema'] ?? null);
            if ($answer === null) {
                continue;
            }
            $row = self::rowOf($registry->schema($answer));
            if ($row !== null) {
                $lists[$row][] = $operation['operationId'];
            } else {
                $reads[$answer][] = $operation['operationId'];
            }
        }
        $problems = [];
        $found = [];
        foreach ($described as $index => $operation) {
            $ifMatch = $operation['operation']['x-ifMatch'] ?? null;
            if (! is_array($ifMatch) || ! is_string($ifMatch[RequireIfMatch::OF] ?? null)) {
                continue;
            }
            $name = $ifMatch[RequireIfMatch::OF];
            if (! array_key_exists($name, $found)) {
                $found[$name] = $this->readOf($name, $gets, $reads, $lists, $whole);
            }
            [$read, $problem] = $found[$name];
            if ($problem !== null) {
                $problems[] = "{$operation['operationId']}: takes the tag of {$name}, and {$problem}";
            }
            if ($read === null) {
                continue;
            }
            $written = [RequireIfMatch::OF => $name, self::READ => $read];
            foreach ($ifMatch as $key => $value) {
                $written[$key] ??= $value;
            }
            $described[$index]['operation']['x-ifMatch'] = $written;
        }

        return [$described, $problems];
    }

    /**
     * The read that gives one record's tag, or what keeps it from being found.
     *
     * @param  string  $name  The name the tag is of.
     * @param  array<string, true>  $gets  The GETs written, by id.
     * @param  array<string, list<string>>  $reads  The GETs that answer each schema.
     * @param  array<string, list<string>>  $lists  The lists whose row is each schema.
     * @param  bool  $whole  Whether a read not among the operations is a problem.
     * @return array{0: ?string, 1: ?string} The read's id, and the problem; each null where there is none.
     */
    private function readOf(string $name, array $gets, array $reads, array $lists, bool $whole): array
    {
        if (! $this->paths->hasResource($name)) {
            // The walk of the routes reports a name no record's answer is registered for.
            return [null, null];
        }
        $answer = $this->paths->getResource($name);
        if ($answer instanceof NamedReadPathRecordResource) {
            $read = lcfirst((new \ReflectionClass($answer->read()))->getShortName());
            if (isset($gets[$read])) {
                return [$read, null];
            }

            return [null, $whole ? "the read its answer names, {$read}, is no GET of the contract" : null];
        }
        $class = $this->classOf($answer);
        if ($class === null) {
            return [null, 'its answer declares no class it builds and names no read; it implements '.NamedReadPathRecordResource::class];
        }
        $schema = lcfirst((new \ReflectionClass($class))->getShortName());
        $candidates = $reads[$schema] ?? $lists[$schema] ?? [];
        if (count($candidates) === 1) {
            return [$candidates[0], null];
        }
        if ($candidates !== []) {
            return [null, 'its record '.$schema.' is answered by '.implode(' and ', $candidates).'; its answer says which, as a '.NamedReadPathRecordResource::class];
        }

        return [null, $whole ? "no GET answers its record {$schema}, nor a list whose row it is" : null];
    }

    /**
     * The class a record's answer makes: the first of its shapes, or the class `lockAndGet` declares.
     *
     * @param  object  $answer  The record's answer.
     * @return ?class-string Null where it declares no one class.
     */
    private function classOf(object $answer): ?string
    {
        if ($answer instanceof ShapedPathRecordResource) {
            return $answer->shapes()[0];
        }
        $type = (new \ReflectionMethod($answer, 'lockAndGet'))->getReturnType();
        if (! $type instanceof \ReflectionNamedType || $type->isBuiltin() || ! class_exists($type->getName())) {
            return null;
        }

        return $type->getName();
    }

    /**
     * The name of the schema a reference names; null for a schema written in place.
     *
     * @param  array<string, mixed>|null|mixed  $schema  The schema as written; anything but an array is none.
     */
    private static function schemaName(mixed $schema): ?string
    {
        $reference = is_array($schema) ? ($schema['$ref'] ?? null) : null;

        return is_string($reference) && str_starts_with($reference, '#/components/schemas/') ? substr($reference, strlen('#/components/schemas/')) : null;
    }

    /**
     * The schema of a page's row; null for a schema that is no page.
     *
     * @param  ?array<string, mixed>  $schema  The schema.
     */
    private static function rowOf(?array $schema): ?string
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        if (! array_key_exists('nextCursor', $properties) || ! is_array($properties['items'] ?? null)) {
            return null;
        }

        return self::schemaName($properties['items']['items'] ?? null);
    }
}
