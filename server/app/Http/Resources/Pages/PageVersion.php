<?php

declare(strict_types=1);

namespace App\Http\Resources\Pages;

use App\Support\PublicId;

/**
 * One version of a page, as the API gives it (docs/design.md CNT-4): the whole page as that change left
 * it, and who made the change. A version is never changed.
 */
final readonly class PageVersion
{
    /**
     * @param  PublicId  $pageId  The page's id.
     * @param  int  $number  Its number, from 1, one more than the version before.
     * @param  string  $title  The title it gave the page.
     * @param  string  $body  The body it gave the page: plain text with marks, exactly as written.
     * @param  ?PageAudience  $audience  Who it showed the page to; null for everyone.
     * @param  ?PublicId  $madeByPersonId  The person who made it; null where an integration key did.
     * @param  \DateTimeInterface  $madeAt  When it was made.
     */
    public function __construct(
        public PublicId $pageId,
        public int $number,
        public string $title,
        public string $body,
        public ?PageAudience $audience,
        public ?PublicId $madeByPersonId,
        public \DateTimeInterface $madeAt,
    ) {}
}
