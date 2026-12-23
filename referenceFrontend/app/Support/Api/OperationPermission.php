<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\ApiClient\BuiltInHolder;
use App\ApiClient\OperationPermissions;
use App\ApiClient\Relationship;
use Closure;
use LogicException;
use OutOfBoundsException;

/**
 * The permission an operation of the API asks, as the generated client carries it (PRM-1, PRM-15,
 * API-10): the one place a control learns what the person must hold, or be, to make the call it makes.
 *
 * A page names the operation a control calls, by its id, and never a permission key, so a control is
 * enabled exactly where its call is allowed. It reads {@see OperationPermissions}, which the contract
 * generates: the key an operation asks for every record, or that it is public, and its built-in holders.
 * An operation the client does not have is a fault of the page that names it, and is thrown.
 */
final class OperationPermission
{
    /** What an operation that asks no key a role is given answers: a public one, or one built in alone. */
    public const string NONE = '';

    /**
     * The permission key an operation asks for every record, or {@see self::NONE} where it asks none a role
     * is given: it is public, or built in alone for the people {@see self::builtInFor()} names.
     *
     * @param  string  $operationId  The operation's id, as the client names its method.
     *
     * @throws LogicException When the client has no such operation.
     */
    public static function of(string $operationId): string
    {
        return self::read(static fn (): string => OperationPermissions::permission($operationId)->value ?? self::NONE, $operationId);
    }

    /**
     * Whether an operation is public: any caller may make it.
     *
     * @param  string  $operationId  The operation's id, as the client names its method.
     *
     * @throws LogicException When the client has no such operation.
     */
    public static function isPublic(string $operationId): bool
    {
        return self::read(static fn (): bool => OperationPermissions::isPublic($operationId), $operationId);
    }

    /**
     * An operation's built-in holders, beside the holders of its key or alone: any one of them is answered.
     *
     * @param  string  $operationId  The operation's id, as the client names its method.
     * @return list<Relationship|BuiltInHolder>
     *
     * @throws LogicException When the client has no such operation.
     */
    public static function builtInFor(string $operationId): array
    {
        return self::read(static fn (): array => OperationPermissions::builtInFor($operationId), $operationId);
    }

    /**
     * The relationships a caller must stand in all at once, each to the record of its path parameter, to be
     * answered an operation built in by record.
     *
     * @param  string  $operationId  The operation's id, as the client names its method.
     * @return list<Relationship> Empty where none of its built-in holders stands by record.
     *
     * @throws LogicException When the client has no such operation.
     */
    public static function builtInForEach(string $operationId): array
    {
        return self::read(static fn (): array => array_values(OperationPermissions::builtInForEach($operationId)), $operationId);
    }

    /**
     * Whether the client has an operation of this id.
     */
    public static function exists(string $operationId): bool
    {
        try {
            OperationPermissions::isPublic($operationId);
        } catch (OutOfBoundsException) {
            return false;
        }

        return true;
    }

    /**
     * One fact of an operation, with an operation the client does not have thrown as a page's fault.
     *
     * @template T
     *
     * @param  Closure(): T  $detail  Reads the fact.
     * @return T
     *
     * @throws LogicException When the client has no such operation.
     */
    private static function read(Closure $detail, string $operationId): mixed
    {
        try {
            return $detail();
        } catch (OutOfBoundsException) {
            throw new LogicException('The API has no operation '.$operationId.'.');
        }
    }
}
