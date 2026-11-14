<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Contracts\PathRecordResolver;
use App\Models\Pages\Page;
use App\Models\Pages\PageVersion;
use App\Support\Pages\PageForAudience;

/**
 * Resolves `pageVersionNumber` in a path (docs/design.md CNT-4): a version of the page the path named
 * before it, by its number. A number of the wrong shape, or one the page has no version of, is not found.
 */
final readonly class PageVersionPathResolver implements PathRecordResolver
{
    /** What a number is: a whole number from 1, written plainly. */
    public const string NUMBER_PATTERN = '^[1-9][0-9]{0,8}$';

    /**
     * @param  PageBook  $book  The pages and their versions.
     */
    public function __construct(private PageBook $book) {}

    /**
     * The version a number names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The page, under `pageId`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?PageVersion
    {
        $named = $resolvedBefore['pageId'] ?? null;
        if ((! $named instanceof Page && ! $named instanceof PageForAudience) || preg_match('/'.self::NUMBER_PATTERN.'/', $value) !== 1) {
            return null;
        }

        return $this->book->findVersion(PageForAudience::pageOf($named), (int) $value);
    }
}
