<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\PermissionHolder;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Support\Admin\Roles\UnreadableResponse;

/**
 * Who holds the global admin permission now, as the person is shown them (docs/design.md PRM-8): every page of
 * listPermissionHolders, up to {@see MOST_PAGES}, read for the card of who has command-line access to the
 * server and for the search its line of pills adds from, so the two offer the same people.
 */
final readonly class GlobalAdminHolders
{
    /** How many holders one page asks for: the largest page a list gives (SEC-48). */
    private const int PAGE = 200;

    /** The most pages read, so one view's cost is bounded. */
    private const int MOST_PAGES = 20;

    /**
     * @param  ApiPool  $pool  The request's reads.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * Every holder, page after page; the refusal of a page, an answer that could not be read among them.
     *
     * @return list<PermissionHolder>|Refusal
     */
    public function every(): array|Refusal
    {
        $holders = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            try {
                $read = $this->pool->listPermissionHolders(PermissionKey::SystemGlobalAdmin->value, $cursor, self::PAGE)->answer();
            } catch (UnexpectedAnswer $failure) {
                $read = UnreadableResponse::of($failure);
            }
            if ($read instanceof Refusal) {
                return $read;
            }
            $holders = [...$holders, ...$read->items];
            $cursor = $read->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $holders;
    }
}
