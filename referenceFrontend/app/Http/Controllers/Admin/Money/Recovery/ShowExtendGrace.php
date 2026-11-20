<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/recoveryCases/{recoveryCaseId}/graceExtension`: the form that extends the grace of the
 * membership a case of a failed payment is for (docs/design.md PAY-26, extendGrace), to a day with a
 * reason, a form's own page that opens in a modal. Where an extension stands, its day and its reason fill
 * the fields. It makes one call, the case, for the membership and the extension.
 */
final readonly class ShowExtendGrace
{
    /** The form's name on its page. */
    public const string FORM = 'extendGrace';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $recoveryCaseId  The case's id, from the path.
     *
     * @throws NotFoundHttpException For a case that is not of a membership's term, which has no grace.
     */
    public function __invoke(string $recoveryCaseId): Response
    {
        $case = $this->api->readRecoveryCase($recoveryCaseId);
        if ($case instanceof Refusal) {
            return $this->pages->refusedPage($case, 'readRecoveryCase', 'Extend grace');
        }
        if ($case->type !== InvoiceLineType::MembershipTerm) {
            throw new NotFoundHttpException('Only a case of a membership has grace to extend.');
        }

        return new Response($this->views->make('admin.money.recovery.extendGrace', ['case' => $case])->render());
    }
}
