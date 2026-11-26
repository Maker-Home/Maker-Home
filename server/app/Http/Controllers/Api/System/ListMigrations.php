<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Http\Requests\System\ListMigrationsRequest;
use App\Http\Resources\System\Migration;
use App\Http\Resources\System\MigrationList;
use App\Services\Database\MigrationStatus;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Database\MigrationEntry;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the database's migrations (docs/design.md ADM-17, OPS-11): the admin's page of the system's status
 * calls it when it opens, and again while a migration's steps run or wait. It lists every migration the
 * database has applied and every one the code holds that waits, the newest first by name, each with the
 * upgrade that applied it and when, null where that was never recorded, whether the code still holds its file, and its deferred steps and cleanup with
 * each one's state, attempts, start, end and error; only those in one state, or whose steps stand one way,
 * when asked. A step recorded as running that no process runs is shown as interrupted. The list is the
 * record of migrations and the code's files, so it is paged by the name it stopped at, sealed as every
 * cursor is. A page is read in a fixed number of statements, but for one question of the lock of each
 * migration on it whose steps have not all succeeded. Under the filter on how the steps stand, the lock is
 * asked of each migration the filter is tried on whose steps have not all succeeded, since how they stand
 * cannot be told without it. It applies and changes nothing.
 */
final readonly class ListMigrations
{
    /**
     * @param  MigrationStatus  $migrations  Where the migrations and their steps stand.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private MigrationStatus $migrations,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the migrations.
     *
     * @param  ListMigrationsRequest  $request  The filters and the page.
     * @return MigrationList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListMigrationsRequest $request): MigrationList|Refusal
    {
        $page = $request->page();
        $before = null;
        if ($page->cursor !== null) {
            $before = $this->pager->open($page->cursor)?->parameter('name');
            if (! is_string($before)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
        }
        $found = $this->migrations->page($request->state(), $request->stepsState(), $before, $page->limit);
        $last = $found->items === [] ? null : $found->items[array_key_last($found->items)];
        $nextCursor = $found->more && $last !== null
            ? $this->pager->seal(new Cursor(['name' => $last->name]))
            : null;

        $counted = Page::counted($found->items, $nextCursor, $page, $found->whole);

        return new MigrationList(array_map(static fn (MigrationEntry $entry): Migration => Migration::of($entry), $found->items), $nextCursor, $counted->totalSize, $counted->totalSizeIsMore);
    }
}
