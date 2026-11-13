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

/**
 * Pages a list by cursor (docs/design.md API-5, SEC-48, SEC-10), on Laravel's own cursor pagination.
 *
 * Laravel's cursor is the values of the order columns of the page's last row, so it carries row keys,
 * which never leave the server. The cursor a caller is given is that cursor sealed with the keyring:
 * encrypted and authenticated under its own derived key, then written in URL-safe base64. A cursor that
 * was changed, or made under a retired key, is refused as malformed, never read, and so is one sealed
 * here for another list, which lacks a column this list is ordered by. The query must be
 * ordered by columns that make the order total, the last of them unique.
 */
final readonly class CursorPager
{
    /** The derived key that seals cursors. */
    public const string PURPOSE_NAME = 'listCursor';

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
        $next = $paginator->nextCursor();

        return new Page(array_values($paginator->items()), $next === null ? null : $this->seal($next));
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
