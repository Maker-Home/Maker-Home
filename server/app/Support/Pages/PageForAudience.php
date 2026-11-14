<?php

declare(strict_types=1);

namespace App\Support\Pages;

use App\Contracts\Permissions\AudienceRecord;
use App\Models\Pages\Page;
use App\Models\Pages\PageVersion;
use App\Services\Pages\PagePathResolver;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A page that is shown to a set of people, as a path names it (docs/design.md CNT-1, CNT-2): the page and
 * the version it stands at, which names the set.
 *
 * It is a record for a set of people, so the permission function reaches it through `audience` for a
 * caller in the set, and refuses any other with `audienceExcludes`, naming the set, since a page is no
 * person's record and its being there is no secret (decision 52 of the plan). A page for everyone, and a
 * retired one, is named by its plain record instead ({@see PagePathResolver}), which no relationship
 * reaches: a page for everyone is read at its public address, and a retired one by nobody but an admin.
 */
final readonly class PageForAudience implements AudienceRecord
{
    /**
     * @param  Page  $page  The page, not retired.
     * @param  PageVersion  $current  The version it stands at, which names a set.
     * @param  PeopleSetChoice  $audience  The set that version names.
     */
    public function __construct(
        public Page $page,
        public PageVersion $current,
        public PeopleSetChoice $audience,
    ) {}

    /**
     * The set of people the page is for.
     */
    #[\Override]
    public function audience(): PeopleSetChoice
    {
        return $this->audience;
    }

    /**
     * The page, whichever way a path named it.
     *
     * @param  Page|self  $named  What the path's `pageId` was resolved to.
     */
    public static function pageOf(Page|self $named): Page
    {
        return $named instanceof self ? $named->page : $named;
    }
}
