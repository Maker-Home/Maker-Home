<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\QueryException;

/**
 * What a failed database statement is said to be, wherever the failure is stored or logged (docs/design.md
 * LOG-3): the SQLSTATE, the first line of the database's own message, and the statement with its values
 * still as placeholders.
 *
 * PostgreSQL's message can carry a row's values: its DETAIL line holds the duplicate key or the whole
 * failing row, and a data exception (SQLSTATE class 22) quotes the refused value in its first line. So
 * the DETAIL line and anything after the first line are always left out, and a data exception keeps only
 * its SQLSTATE. Laravel's own message keeps the connection's host and the statement; only the statement
 * is kept here, and with bound values masked it holds no value either. Any other failure is described by
 * its own message.
 */
final class DatabaseFailure
{
    /** The SQLSTATE class of a data exception, whose first line quotes the value. */
    private const string DATA_EXCEPTION_CLASS = '22';

    /**
     * Describe a failure.
     *
     * @param  \Throwable  $failure  What was thrown.
     */
    public static function describe(\Throwable $failure): string
    {
        if (! $failure instanceof \PDOException) {
            return $failure->getMessage();
        }
        $state = self::state($failure);
        $driverMessage = $failure instanceof QueryException ? ($failure->getPrevious()?->getMessage() ?? '') : $failure->getMessage();
        $firstLine = trim((string) strtok($driverMessage, "\r\n"));
        $described = str_starts_with($state, self::DATA_EXCEPTION_CLASS)
            ? "SQLSTATE[{$state}]: a value was refused (a data exception)."
            : ($firstLine !== '' ? $firstLine : "SQLSTATE[{$state}]");
        if ($failure instanceof QueryException) {
            $described .= ' (SQL: '.$failure->getSql().')';
        }

        return $described;
    }

    /**
     * The failure's SQLSTATE, five characters.
     *
     * @param  \PDOException  $failure  The failure.
     */
    private static function state(\PDOException $failure): string
    {
        $state = $failure->errorInfo[0] ?? null;

        return is_string($state) && $state !== '' ? $state : (string) $failure->getCode();
    }
}
