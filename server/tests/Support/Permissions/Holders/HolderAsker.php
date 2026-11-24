<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

/**
 * One asker of the table of holders, a row of it: an operation, a second ask of its own code, an include
 * of a read, or a field a read shows with a permission or by its visibility class.
 */
final readonly class HolderAsker
{
    /** An operation, answered by its status and code. */
    public const string OPERATION = 'operation';

    /** A second ask of an operation's own code, made by its body. */
    public const string SECOND_ASK = 'secondAsk';

    /** An include of a read, answered `shown` or `absent`, or by the read's refusal. */
    public const string INCLUDE = 'include';

    /** A field of a read's answer, answered `shown` or `absent`, or by the read's refusal. */
    public const string FIELD = 'field';

    /**
     * @param  string  $name  The row's name.
     * @param  string  $operationId  The operation it calls, by its id after the overhaul.
     * @param  string  $method  The operation's method in the contract read.
     * @param  string  $path  The operation's path in the contract read, `/api/v1/...`.
     * @param  bool  $ifMatch  Whether the operation takes its record's tag in `If-Match`.
     * @param  string  $type  What it asks: one of the constants.
     * @param  string  $what  The include or the field it reads; empty for an operation.
     * @param  ?array<string, mixed>  $body  The body it sends, with the world's placeholders; null sends none.
     */
    public function __construct(
        public string $name,
        public string $operationId,
        public string $method,
        public string $path,
        public bool $ifMatch,
        public string $type,
        public string $what,
        public ?array $body,
    ) {}

    /**
     * The names of the path's parameters, in path order.
     *
     * @return list<string>
     */
    public function parameters(): array
    {
        preg_match_all('/\{(\w+)\}/', $this->path, $found);

        return $found[1];
    }
}
