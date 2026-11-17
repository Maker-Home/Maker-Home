<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Support\Api\Caller;
use App\Support\Includes\Included;
use App\Support\Recovery\RecoveryCaseView;
use App\Support\Recovery\RecoveryFollowUp;

/**
 * The answers of cases of failed payments (docs/design.md PAY-22, PAY-26, PAY-35): each case as it stands
 * with how admins follow it through, read for a whole page at once, so a page costs a fixed number of
 * statements but for whether what an open case is for has ended ({@see RecoveryReader::viewsOf()}).
 */
final readonly class RecoveryCaseAnswers
{
    /**
     * @param  RecoveryReader  $reader  The cases as they stand.
     * @param  RecoveryFollowUps  $followUps  How admins follow them through.
     * @param  RecoveryAdminNames  $names  Whether the caller may see the name of an admin who holds one.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryFollowUps $followUps,
        private RecoveryAdminNames $names,
    ) {}

    /**
     * The rows of a list of cases, which leave out what a case's read alone gives.
     *
     * @param  list<RecoveryCase>  $cases  The cases.
     * @param  Caller  $caller  Who is calling.
     * @return list<RecoveryCaseDetail> In the order given.
     */
    public function rows(array $cases, Caller $caller): array
    {
        $views = $this->reader->viewsOf($cases);
        $followUps = $this->followUps->of($views);
        $nameShown = $this->names->shownTo($caller, self::holders($followUps));

        return array_map(static fn (RecoveryCaseView $view): RecoveryCaseDetail => RecoveryCaseDetail::of($view, $followUps[$view->case->id], $nameShown, false), $views);
    }

    /**
     * One case whole, as its read and the acts on it answer it.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  Caller  $caller  Who is calling.
     * @param  ?Included  $included  What the read gives beside the case for the includes named; null where the call sent no `include`.
     */
    public function whole(RecoveryCase $case, Caller $caller, ?Included $included = null): RecoveryCaseDetail
    {
        $view = $this->reader->view($case);
        $followUps = $this->followUps->of([$view]);

        return RecoveryCaseDetail::of($view, $followUps[$case->id], $this->names->shownTo($caller, self::holders($followUps)), true, $included);
    }

    /**
     * The admins who hold some cases, each once.
     *
     * @param  array<int, RecoveryFollowUp>  $followUps  How the cases are followed through.
     * @return list<Person>
     */
    private static function holders(array $followUps): array
    {
        $holders = [];
        foreach ($followUps as $followUp) {
            if ($followUp->heldBy !== null) {
                $holders[$followUp->heldBy->id] = $followUp->heldBy;
            }
        }

        return array_values($holders);
    }
}
