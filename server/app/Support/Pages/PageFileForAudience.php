<?php

declare(strict_types=1);

namespace App\Support\Pages;

use App\Contracts\Permissions\AudienceRecord;
use App\Models\Pages\PageFile;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A file of a page that is shown to a set of people, as a path names it (docs/design.md CNT-3, SEC-10):
 * files obey the page, so the file is a record for the page's set and is reached, and refused, exactly as
 * its page is. An id that names no file of such a page is given the same way, holding no file, so a
 * caller outside the set is refused as for the page whether the id names a file or not, and learns
 * nothing of which files the page holds; a caller who reaches the page is then answered not found. A file
 * of a page for everyone, or of a retired one, is named by its plain record.
 */
final readonly class PageFileForAudience implements AudienceRecord
{
    /**
     * @param  ?PageFile  $file  The file; null where the id names no file of the page.
     * @param  PeopleSetChoice  $audience  The set its page is for.
     */
    public function __construct(
        public ?PageFile $file,
        public PeopleSetChoice $audience,
    ) {}

    /**
     * The set of people the file's page is for.
     */
    #[\Override]
    public function audience(): PeopleSetChoice
    {
        return $this->audience;
    }

    /**
     * The file, whichever way a path named it; null where the id names no file of its page.
     *
     * @param  PageFile|self  $named  What the path's `pageFileId` was resolved to.
     */
    public static function fileOf(PageFile|self $named): ?PageFile
    {
        return $named instanceof self ? $named->file : $named;
    }
}
