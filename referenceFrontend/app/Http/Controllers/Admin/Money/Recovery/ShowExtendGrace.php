<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiPool;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/recovery-cases/{recoveryCaseId}/grace-extension`: the form that extends the grace of the
 * membership a case of a failed payment is for (docs/design.md PAY-26, extendGrace), to a day with a
 * reason, a form's own page that opens in a modal. Where an extension stands, its day and its reason fill
 * the fields. It reads the case, for the membership and the extension, and the membership, whose version tag
 * the form carries ({@see RecordTags}); none where the person may not read it, and the server then asks none.
 */
final readonly class ShowExtendGrace
{
    /** The form's name on its page. */
    public const string FORM = 'extendGrace';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Whether the person may read the membership.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     *
     * @throws NotFoundHttpException For a case that is not of a membership's term, which has no grace.
     */
    public function __invoke(Request $request, string $recoveryCaseId): Response
    {
        $this->access->token();
        $case = $this->pool->readRecoveryCase($recoveryCaseId)->answer();
        if ($case instanceof Refusal) {
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Extend grace');
        }
        if ($case->type !== InvoiceLineType::MembershipTerm) {
            throw new NotFoundHttpException('Only a case of a membership has grace to extend.');
        }

        $membership = $this->access->mayCall('readMembership') ? $this->pool->readMembership($case->forId)->answer() : null;

        return new Response($this->views->make('admin.money.recovery.extendGrace', [
            'case' => $case,
            'etag' => RecordTags::forForm($request, self::FORM, $membership === null || $membership instanceof Refusal ? null : $membership->etag),
        ])->render());
    }
}
