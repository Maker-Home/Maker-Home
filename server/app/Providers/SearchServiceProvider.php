<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\ChangedRecordsListener;
use App\Contracts\OwnServiceHttp;
use App\Contracts\PathRecordResolver;
use App\Contracts\Search\SearchEngine;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\SearchGroup;
use App\Jobs\Search\CatchUpSearch;
use App\Services\Search\GuardedSearchEngine;
use App\Services\Search\KeepSearchCurrent;
use App\Services\Search\NoSearchEngine;
use App\Services\Search\SearchGroupPathResolver;
use App\Services\Search\TypesenseSearchEngine;
use App\Support\Api\PathRecords;
use App\Support\Audit\ChangedRecordsListeners;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Search\SearchEngineConfiguration;
use App\Support\Search\SearchQueue;
use App\Support\Search\SearchSettings;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * The search part (docs/design.md ADM-13, D212, D261): the registry of what can be searched, which each
 * part that offers a type adds its source to from its own service provider, the search engine, the
 * settings of search, the groups a path names, the listener that keeps the engine's copy in step after
 * each change, and the hourly catch-up. The search part names no other part.
 */
final class SearchServiceProvider extends ServiceProvider
{
    /**
     * Bind the registry of sources, one for the process, and the search engine: where the server's
     * environment gives its host and its key, the engine the system runs, inside its guard; and otherwise
     * the engine of a server with none set up.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SearchSources::class);
        $this->app->singleton(SearchEngine::class, static function (Application $app): SearchEngine {
            [$hostname, $port, $key] = [config('search.hostname'), config('search.port'), config('search.key')];
            $configuration = SearchEngineConfiguration::fromValues($hostname, $port, $key);
            if ($configuration === null) {
                return new NoSearchEngine((string) SearchEngineConfiguration::missingVariable($hostname, $port, $key));
            }

            return new GuardedSearchEngine(new TypesenseSearchEngine($configuration, $app->make(OwnServiceHttp::class), $app->make(SettingsReader::class)), $app->make(LoggerInterface::class));
        });
        $this->app->singleton(SearchQueue::class, static fn (): SearchQueue => new SearchQueue);
    }

    /**
     * Declare the settings: the limit on one search. Resolve a group a path names; listen to changed records; schedule the
     * catch-up hourly.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SearchSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(SearchSettings::FIND_SECONDS, SettingChecks::between(1, SearchSettings::MOST_FIND_SECONDS));

        $this->app->make(PathRecords::class)->register('searchGroupKey', fn (): PathRecordResolver => $this->app->make(SearchGroupPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('searchGroupKey', 'The key of a group of search.', enum: SearchGroup::class);
        $this->app->make(ChangedRecordsListeners::class)->add(fn (): ChangedRecordsListener => $this->app->make(KeepSearchCurrent::class));
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(CatchUpSearch::class)->name(CatchUpSearch::key())->hourly();
        });
    }
}
