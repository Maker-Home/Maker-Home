<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\SessionReviews\SessionReviewSummaryInclude;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\References;
use App\Support\Includes\Included;

/**
 * What the reviews of a program's sessions say, naming nobody (EVT-47): the figures of each
 * question over the sessions enough people answered. Each session with its counts, its figures and its words,
 * newest first, is an include of its read. A session with fewer answered reviews than the organization's fewest gives its counts
 * alone, and counts toward no figure of the program, so a small session tells nothing of who wrote what.
 */
#[Example(['minimum' => 3, 'answered' => 12])]
final readonly class SessionReviewSummary
{
    /**
     * @param  Reference  $program  The program.
     * @param  int  $minimum  The fewest answered reviews a session needs before its figures and words are given.
     * @param  int  $answered  How many reviews the figures of the program count: those of the sessions shown.
     * @param  list<SessionReviewFigure>  $figures  What those answers say to each question of a scale or of Yes or No.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<SessionReviewSummaryInclude>  $includable  Every include this caller may be given for this summary, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<SessionReviewSummaryInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        #[References('program')] public Reference $program,
        public int $minimum,
        public int $answered,
        public array $figures,
        /** @var array<string, object> */
        #[IncludeDependent(SessionReviewSummaryInclude::class)] public ?array $included = null,
        /** @var list<SessionReviewSummaryInclude> */
        #[IncludeDependent(SessionReviewSummaryInclude::class)] public ?array $includable = null,
        /** @var list<SessionReviewSummaryInclude> */
        #[IncludeDependent(SessionReviewSummaryInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The summary with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a summary among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<SessionReviewSummaryInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof SessionReviewSummaryInclude));
    }
}
