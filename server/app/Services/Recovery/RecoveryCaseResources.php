<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Memberships\Membership;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\GraceExtensionViews;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Includes\Included;
use App\Support\Memberships\GraceExtensionView;
use App\Support\Recovery\RecoveryCaseView;

/**
 * The answers of cases of failed payments (docs/design.md PAY-22, PAY-26, PAY-35): each case as it stands
 * with how admins follow it through, and for a case of a membership's term the last day of its grace and an
 * admin's extension of it (PAY-26), read for a whole page at once, so a page costs a fixed number of
 * statements but for whether what an open case is for has ended ({@see RecoveryReader::viewsOf()}).
 */
final readonly class RecoveryCaseResources
{
    /**
     * @param  RecoveryReader  $reader  The cases as they stand.
     * @param  RecoveryFollowUps  $followUps  How admins follow them through.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  MembershipStatuses  $statuses  The facts of the memberships the cases are for.
     * @param  GraceExtensionViews  $extensions  The extensions of their grace in force.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private RecoveryReader $reader,
        private RecoveryFollowUps $followUps,
        private PersonMentions $mentions,
        private MembershipStatuses $statuses,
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
        $mentionGiven = $this->mentions->givenTo($caller);
        $grace = $this->graceOf($views);

        return array_map(static fn (RecoveryCaseView $view): RecoveryCaseDetail => RecoveryCaseDetail::of($view, $followUps[$view->case->id], $mentionGiven, false, null, ($grace[$view->case->id] ?? null)['graceEndsOn'] ?? null, ($grace[$view->case->id] ?? null)['graceExtension'] ?? null), $views);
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

        return RecoveryCaseDetail::of($view, $followUps[$case->id], $this->mentions->givenTo($caller), true, $included, $grace['graceEndsOn'] ?? null, $grace['graceExtension'] ?? null);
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
        $details = $this->statuses->getDetailsByMembership($list);
        $today = $this->days->today();
        $extensions = $this->extensions->inForceOn($details, $today);
        $grace = [];
        foreach ($views as $view) {
            $membership = $view->case->type === InvoiceLineType::MembershipTerm ? ($memberships[$view->case->for_record] ?? null) : null;
            if ($membership !== null) {
                $grace[$view->case->id] = ['graceEndsOn' => $details[$membership->id]->graceEndsOn($today), 'graceExtension' => $extensions[$membership->id] ?? null];
            }
        }

        return $grace;
    }
}
