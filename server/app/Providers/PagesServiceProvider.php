<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\SearchGroup;
use App\Services\Pages\PageFileNamePathResolver;
use App\Services\Pages\PageFilePathResolver;
use App\Services\Pages\PageFiles;
use App\Services\Pages\PagePathResolver;
use App\Services\Pages\PageReferenceHolder;
use App\Services\Pages\PageSearchSource;
use App\Services\Pages\PageVersionPathResolver;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Files\FilePurposes;
use App\Support\Pages\PageFileName;
use App\Support\People\PersonReferenceHolders;
use App\Support\Search\SearchSources;
use Illuminate\Support\ServiceProvider;

/**
 * The pages part (docs/design.md CNT-1 to CNT-6): pages for everyone or for a set of people, their
 * numbered versions, and the files attached to them.
 *
 * It declares the purpose a page's files are kept for, so the files part keeps them for their page and
 * refuses to delete a page that holds one; resolves the path parameters `pageId`, `pageFileId` and
 * `pageVersionNumber`, which name its records, and `pageFileName`, the name a file is put at, declaring
 * the two that are not ids; and registers its holder of references to people for a merge.
 */
final class PagesServiceProvider extends ServiceProvider
{
    /**
     * Declare the file purpose, the path parameters and the holder.
     */
    public function boot(): void
    {
        $this->app->make(SearchSources::class)->add(SearchGroup::Pages, fn (): SearchSource => $this->app->make(PageSearchSource::class));

        $this->app->make(FilePurposes::class)->declare(PageFiles::purpose());

        $paths = $this->app->make(PathRecords::class);
        $paths->register('pageId', fn (): PathRecordResolver => $this->app->make(PagePathResolver::class));
        $paths->register('pageFileId', fn (): PathRecordResolver => $this->app->make(PageFilePathResolver::class));
        $paths->register('pageVersionNumber', fn (): PathRecordResolver => $this->app->make(PageVersionPathResolver::class));
        $paths->register('pageFileName', fn (): PathRecordResolver => $this->app->make(PageFileNamePathResolver::class));
        $schemas = $this->app->make(PathParameterSchemas::class);
        $schemas->declare('pageVersionNumber', 'The number of a version of the page, from 1.', pattern: PageVersionPathResolver::NUMBER_PATTERN);
        $schemas->declare('pageFileName', 'The name the file is put at on the page: letters, digits, dots, hyphens and underscores, beginning with a letter or a digit.', pattern: PageFileName::PATTERN, maxLength: PageFileName::MAX_LENGTH);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PageReferenceHolder::class));
    }
}
