<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\GraceExtensionViews;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Includes\Included;
use App\Support\Memberships\GraceExtensionView;
use App\Support\Recovery\RecoveryCaseView;
use App\Support\Recovery\RecoveryFollowUp;

/**
 * The answers of cases of failed payments (docs/design.md PAY-22, PAY-26, PAY-35): each case as it stands
 * with how admins follow it through, and for a case of a membership's term the last day of its grace and an
 * admin's extension of it (PAY-26), read for a whole page at once, so a page costs a fixed number of
 * statements but for whether what an open case is for has ended ({@see RecoveryReader::viewsOf()}).
 */
final readonly class RecoveryCaseAnswers
{
    /**
     * @param  RecoveryReader  $reader  The cases as they stand.
     * @param  RecoveryFollowUps  $followUps  How admins follow them through.
     * @param  RecoveryAdminNames  $names  Whether the caller may see the name of an admin who holds one.
     * @param  MembershipStandings  $standings  The facts of the memberships the cases are for.
     * @param  GraceExtensionViews  $extensions  The extensions of their grace in force.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryFollowUps $followUps,
        private RecoveryAdminNames $names,
        private MembershipStandings $standings,
        private GraceExtensionViews $extensions,
        private MembershipDays $days,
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
        $grace = $this->graceOf($views);

        return array_map(static fn (RecoveryCaseView $view): RecoveryCaseDetail => RecoveryCaseDetail::of($view, $followUps[$view->case->id], $nameShown, false, null, ($grace[$view->case->id] ?? null)['graceEndsOn'] ?? null, ($grace[$view->case->id] ?? null)['graceExtension'] ?? null), $views);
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

        $grace = $this->graceOf([$view])[$case->id] ?? null;

        return RecoveryCaseDetail::of($view, $followUps[$case->id], $this->names->shownTo($caller, self::holders($followUps)), true, $included, $grace['graceEndsOn'] ?? null, $grace['graceExtension'] ?? null);
    }

    /**
     * For each case of a membership's term, the last day of the membership's grace today and the
     * extension of it in force, the memberships, their facts and their extensions each read once.
     *
     * @param  list<RecoveryCaseView>  $views  The cases.
     * @return array<int, array{graceEndsOn: ?string, graceExtension: ?GraceExtensionView}> By the case's row key; a case of anything else is left out.
     */
    private function graceOf(array $views): array
    {
        $ids = [];
        foreach ($views as $view) {
            if ($view->case->type === InvoiceLineType::MembershipTerm) {
                $ids[$view->case->for_record] = $view->case->for_record;
            }
        }
        if ($ids === []) {
            return [];
        }
        /** @var array<string, Membership> $memberships */
        $memberships = Membership::query()->whereIn('public_id', array_values($ids))->get()->keyBy('public_id')->all();
        $list = array_values($memberships);
        $facts = $this->standings->factsOf($list);
        $today = $this->days->today();
        $extensions = $this->extensions->inForceOn($facts, $today);
        $grace = [];
        foreach ($views as $view) {
            $membership = $view->case->type === InvoiceLineType::MembershipTerm ? ($memberships[$view->case->for_record] ?? null) : null;
            if ($membership !== null) {
                $grace[$view->case->id] = ['graceEndsOn' => $facts[$membership->id]->graceEndsOn($today), 'graceExtension' => $extensions[$membership->id] ?? null];
            }
        }

        return $grace;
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
