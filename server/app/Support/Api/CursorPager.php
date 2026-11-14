<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Str;

/**
 * Pages a list by cursor (docs/design.md API-5, SEC-48, SEC-10), on Laravel's own cursor pagination.
 *
 * Laravel's cursor is the values of the order columns of the page's last row, so it carries row keys,
 * which never leave the server. The cursor a caller is given is that cursor sealed with the keyring:
 * encrypted and authenticated under its own derived key, then written in URL-safe base64. A cursor that
 * was changed, or made under a retired key, is refused as malformed, never read, and so is one sealed
 * here for another list, which lacks a column this list is ordered by. The query must be
 * ordered by columns that make the order total, the last of them unique.
 *
 * Laravel writes a moment into its cursor as text to the second, so a list ordered by a moment would
 * skip, on the next page, the rows made in the same second as the page's last row. A moment is written
 * here with its microseconds and its offset instead.
 */
final readonly class CursorPager
{
    /** The derived key that seals cursors. */
    public const string PURPOSE_NAME = 'listCursor';

    /** How a moment is written into a cursor: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  Keyring  $keyring  Seals and opens cursors.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * One page of a query.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query  The list's query, filtered and ordered.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<mixed>|Refusal A refusal with code `malformed` when the cursor is not one this server
     *                             sealed for a list ordered as this one is.
     */
    public function page(EloquentBuilder|QueryBuilder $query, PageRequest $page): Page|Refusal
    {
        $cursor = null;
        if ($page->cursor !== null) {
            $cursor = $this->open($page->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        try {
            $paginator = $query->cursorPaginate($page->limit, ['*'], 'cursor', $cursor);
        } catch (\UnexpectedValueException) {
            // Laravel's answer to a cursor that lacks a column the list is ordered by: one another list sealed.
            return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
        }
        $items = array_values($paginator->items());
        $next = $paginator->nextCursor();
        if ($next !== null && $items !== []) {
            $next = $this->withWholeMoments($next, $items[count($items) - 1]);
        }

        return new Page($items, $next === null ? null : $this->seal($next));
    }

    /**
     * The cursor that goes on after one row of a page Laravel read, with each of the row's moments as it
     * is stored, to the microsecond: for a list that reads in chunks and stops at a row of its own
     * choosing, as a list kept to a derived fact does.
     *
     * @param  CursorPaginator<array-key, mixed>  $paginator  The chunk the row was read in.
     * @param  Model|\stdClass  $row  The row: a model, or a row of a plain query.
     */
    public function cursorAfter(CursorPaginator $paginator, Model|\stdClass $row): Cursor
    {
        return $this->withWholeMoments($paginator->getCursorForItem($row), $row);
    }

    /**
     * The next page's cursor with each moment of the last row as it is stored, to the microsecond.
     *
     * @param  Cursor  $cursor  Laravel's cursor, made from the last row.
     * @param  object  $last  The page's last row: a model, or a row of a plain query.
     */
    private function withWholeMoments(Cursor $cursor, object $last): Cursor
    {
        $parameters = $cursor->toArray();
        unset($parameters['_pointsToNextItems']);
        foreach (array_keys($parameters) as $name) {
            $column = Str::afterLast($name, '.');
            $value = $last instanceof Model ? $last->getAttribute($column) : ($last->{$column} ?? null);
            if ($value instanceof \DateTimeInterface) {
                $parameters[$name] = $value->format(self::MOMENT_FORMAT);
            }
        }

        return new Cursor($parameters, $cursor->pointsToNextItems());
    }

    /**
     * A cursor as the caller is given it.
     *
     * @param  Cursor  $cursor  Laravel's cursor.
     */
    public function seal(Cursor $cursor): string
    {
        return rtrim(strtr(base64_encode($this->keyring->encrypt($this->purpose(), $cursor->encode())), '+/', '-_'), '=');
    }

    /**
     * Laravel's cursor from what a caller sent, when this server sealed it.
     *
     * @param  string  $sealed  The cursor as sent.
     * @return ?Cursor Null when it was not sealed here, was changed, or cannot be read.
     */
    public function open(string $sealed): ?Cursor
    {
        $stored = base64_decode(strtr($sealed, '-_', '+/'), true);
        if ($stored === false || ! $this->keyring->isEncrypted($stored)) {
            return null;
        }
        try {
            $encoded = $this->keyring->decrypt($this->purpose(), $stored);
        } catch (\RuntimeException) {
            return null;
        }

        return Cursor::fromEncoded($encoded);
    }

    /**
     * The key purpose of cursors.
     */
    private function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }
}
