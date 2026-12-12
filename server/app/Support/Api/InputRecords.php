<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Middleware\RefuseUnknownInputIds;
use App\Http\Middleware\ResolveInputIds;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * The records the ids of a call's input name, as the step that resolves them found them
 * ({@see ResolveInputIds}), kept on the request by each field's full path, so an operation
 * takes a record from here and never looks it up a second time.
 */
final readonly class InputRecords
{
    private const string ATTRIBUTE = 'mh.inputRecords';

    /**
     * @param  array<string, object>  $records  Each record, by the full path of the field that named it: `access.tools.0.toolId`.
     * @param  ?Refusal  $unknown  The answer to the first id of a field the step only finds that names nothing,
     *                             given where the operation answers success all the same
     *                             ({@see RefuseUnknownInputIds}); null where every such id names a record.
     */
    public function __construct(
        public array $records,
        public ?Refusal $unknown = null,
    ) {}

    /**
     * The records of a request; none where its input named no record or the step did not run.
     *
     * @param  Request  $request  The request.
     */
    public static function of(Request $request): self
    {
        $kept = $request->attributes->get(self::ATTRIBUTE);

        return $kept instanceof self ? $kept : new self([]);
    }

    /**
     * Keep these records on a request.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * The record a field named, where it is of a class: where an operation takes it, so it refuses a field with an id
     * of none here, after every refusal it gives first, in the words it refuses a record of it the caller may not
     * use, which for a field the step only finds are {@see ResolveInputIds::unknown()}.
     *
     * @template T of object
     *
     * @param  string  $field  The field's full path.
     * @param  class-string<T>  $class  The class the record is of.
     * @return ?T
     */
    public function one(string $field, string $class): ?object
    {
        $record = $this->records[$field] ?? null;

        return $record instanceof $class ? $record : null;
    }
}
