<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Enums\SettingType;
use App\Services\Search\SearchCircuitBreaker;
use App\Support\SettingDeclaration;

/**
 * The settings of search (docs/design.md ADM-13, SEC-48): how long one search may take at the engine, and
 * when search pauses before asking an engine that does not answer.
 */
final readonly class SearchSettings
{
    /**
     * The seconds one call that finds may take at the engine before it is a fault and the search is
     * answered as not working now: the largest cost of a search is held to it (SEC-48).
     */
    public const string FIND_SECONDS = 'searchFindSeconds';

    /** The seconds a search may take until the setting is changed. */
    public const int DEFAULT_FIND_SECONDS = 2;

    /** The most seconds the setting may give: a search answers a person who is waiting. */
    public const int MOST_FIND_SECONDS = 10;

    /**
     * How many calls in a row the engine may leave without an answer, timed out or not connected, before
     * search pauses ({@see SearchCircuitBreaker}).
     */
    public const string FAILURES_BEFORE_PAUSE = 'searchFailuresBeforePause';

    /**
     * Three: one call left unanswered may be chance, three in a row is an engine that is not answering, and
     * three hold a worker for no more than three times the search's own limit.
     */
    public const int DEFAULT_FAILURES_BEFORE_PAUSE = 3;

    /** The most calls in a row the setting may give, so a slow engine never holds the workers for long. */
    public const int MOST_FAILURES_BEFORE_PAUSE = 10;

    /** The seconds search pauses, asking the engine nothing, once it has not answered enough calls in a row. */
    public const string PAUSE_SECONDS = 'searchPauseSeconds';

    /**
     * Thirty: a pause costs one trial call of a worker's time, so a minute of a member's searches against
     * a hanging engine holds a worker for a few seconds, and search comes back within half a minute of the
     * engine.
     */
    public const int DEFAULT_PAUSE_SECONDS = 30;

    /** The fewest seconds a pause may last. */
    public const int LEAST_PAUSE_SECONDS = 5;

    /** The most seconds a pause may last. */
    public const int MOST_PAUSE_SECONDS = 600;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::FIND_SECONDS, SettingType::Integer, self::DEFAULT_FIND_SECONDS),
            new SettingDeclaration(self::FAILURES_BEFORE_PAUSE, SettingType::Integer, self::DEFAULT_FAILURES_BEFORE_PAUSE),
            new SettingDeclaration(self::PAUSE_SECONDS, SettingType::Integer, self::DEFAULT_PAUSE_SECONDS),
        ];
    }
}
