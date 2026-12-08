<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\Violation;
use App\ApiClient\ViolationList;
use App\Contracts\PooledReader;
use App\Http\Controllers\Admin\Violations\ViolationThresholds;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Http\Request;

/**
 * The cards of the Violations section of a person's page ({@see ShowPerson}, docs/design.md VIO-10, ADM-2): a
 * page of the person's violations, the newest that happened first (listPersonViolations), by the cursor the
 * address carries, and the two thresholds of points ({@see ViolationThresholds}), each asked once the person is
 * given and only where the section opens. The tally, how many count, the points and the threshold reached,
 * comes with the person's read (`violations`). The last review is the newest review on the violations of the
 * page.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
#[Scoped]
final class PersonViolationsReader implements PooledReader
{
    /** The query's name of the violations' cursor. */
    public const string CURSOR = 'violationsCursor';

    /** The part of the Violations card. */
    public const string CARD = 'personViolations';

    /** The part of the Tally card. */
    public const string TALLY = 'personViolationTally';

    /** The part of the Last review card. */
    public const string REVIEW = 'personLastReview';

    /**
     * The parts Withdraw and Review, opened from the tab, redraw: the Violations card, the Tally and the Last
     * review, the Summary of the At a glance column, which sums up the tally, and the activity, which records a
     * withdrawal.
     */
    public const string PARTS = self::CARD.' '.self::TALLY.' '.self::REVIEW.' personSummary personActivity';

    /** How many violations a page shows. */
    public const int PAGE = 25;

    /** The cursor of the page of violations; null for the first. */
    private ?string $cursor = null;

    /** Whether the reads were asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<ViolationList> The page of violations; null where it was not asked. */
    private ?PendingCall $violations = null;

    /** @var ?PendingCall<ViolationList> The first page, which the Last review reads where a later page is shown; null where it was not asked. */
    private ?PendingCall $firstPage = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ViolationThresholds  $thresholds  The two thresholds.
     * @param  RefusalsForPeople  $refusals  A refused list, as the card shows it.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly ApiPool $pool,
        private readonly ViolationThresholds $thresholds,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Take the cursor the page's address carries, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->cursor = FormInput::query($request, self::CURSOR);
        $this->asked = false;
        $this->violations = null;
        $this->firstPage = null;
    }

    /**
     * Ask, once, for the page of violations and the two thresholds.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        $this->violations = $this->pool->listPersonViolations($person->id, cursor: $this->cursor, limit: self::PAGE, returnTotalSize: true);
        // The Last review reads the newest violations, whatever page the table shows.
        if ($this->cursor !== null) {
            $this->firstPage = $this->pool->listPersonViolations($person->id, limit: self::PAGE);
        }
        $this->thresholds->ask();
    }

    /**
     * What the section's cards draw, by the names its view takes: the page of violations or its refusal fit to
     * show, the two thresholds' points, null where they could not be read, and the newest review on the first page.
     *
     * @return array{violations: ViolationList|ShownRefusal|null, violationsCursor: ?string, suspendAt: ?int, endAt: ?int, lastReviewed: ?Violation}
     */
    public function shown(): array
    {
        $this->ask();
        $list = $this->violations?->answer();
        $violations = $list instanceof Refusal ? $this->refusals->forPerson($list, 'listPersonViolations') : $list;
        $lastReviewed = null;
        $first = $this->firstPage === null ? $violations : $this->firstPage->answer();
        foreach ($first instanceof ViolationList ? $first->items : [] as $violation) {
            if ($violation->review !== null && ($lastReviewed === null || $violation->review->reviewedAt > $lastReviewed->review?->reviewedAt)) {
                $lastReviewed = $violation;
            }
        }

        return [
            'violations' => $violations,
            'violationsCursor' => $this->cursor,
            'suspendAt' => ViolationThresholds::points($this->thresholds->suspend()),
            'endAt' => ViolationThresholds::points($this->thresholds->end()),
            'lastReviewed' => $lastReviewed,
        ];
    }

    /**
     * What the section draws where it does not open: nothing.
     *
     * @return array{violations: null, violationsCursor: null, suspendAt: null, endAt: null, lastReviewed: null}
     */
    public static function closed(): array
    {
        return ['violations' => null, 'violationsCursor' => null, 'suspendAt' => null, 'endAt' => null, 'lastReviewed' => null];
    }
}
