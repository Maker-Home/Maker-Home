<?php

declare(strict_types=1);

namespace App\Http\Resources\Pages;

use App\Support\PublicId;

/**
 * One version of a page, as the API gives it (docs/design.md CNT-4): the whole page as that change left
 * it, its files included, and who made the change. A version is never changed. A change to the page's
 * files is a version too: it says what the version before it says, and lists the files after the change.
 */
final readonly class PageVersion
{
    /**
     * @param  PublicId  $pageId  The page's id.
     * @param  int  $number  Its number, from 1, one more than the version before.
     * @param  string  $title  The title it gave the page.
     * @param  string  $body  The body it gave the page: plain text with marks, exactly as written.
     * @param  ?PageAudience  $audience  Who it showed the page to; null for everyone.
     * @param  list<PageVersionFile>  $files  The files the page held as it stood at this version, in the
     *                                        order they were first put, each saying whether its bytes are
     *                                        still kept.
     * @param  ?PublicId  $madeByPersonId  The person who made it; null where an integration key did.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     */
    public function __construct(
        public PublicId $pageId,
        public int $number,
        public string $title,
        public string $body,
        public ?PageAudience $audience,
        public array $files,
        public ?PublicId $madeByPersonId,
        public \DateTimeInterface $createdAt,
    ) {}
}
