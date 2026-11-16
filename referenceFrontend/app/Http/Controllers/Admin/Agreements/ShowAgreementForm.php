<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Agreements;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Agreements;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/agreements/new` and `GET /admin/agreements/{agreementKey}/change`: the form that makes an
 * agreement with the text of its first version, or changes one (docs/design.md AGR-1, AGR-3). Both ask
 * its name, whether it holds memberships until it is signed, and whether signatures expire, with "no"
 * chosen for a new one; a new one also asks its key and its text, which never change. The list opens it
 * in a modal, and it is a page of its own with script off.
 */
final readonly class ShowAgreementForm
{
    /**
     * @param  Agreements  $agreements  The agreement changed, from the list.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Agreements $agreements,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  ?string  $agreementKey  The agreement changed, from the path; null for a new one.
     *
     * @throws NotFoundHttpException For a key no agreement has.
     */
    public function __invoke(?string $agreementKey = null): Response
    {
        $agreement = null;
        if ($agreementKey !== null) {
            $agreement = $this->agreements->find($agreementKey);
            if ($agreement instanceof Refusal) {
                return $this->pages->refusedPage($agreement, 'listAgreements', 'Change the agreement');
            }
            if ($agreement === null) {
                throw new NotFoundHttpException;
            }
        }

        return new Response($this->views->make('admin.agreements.form', ['agreement' => $agreement])->render());
    }
}
