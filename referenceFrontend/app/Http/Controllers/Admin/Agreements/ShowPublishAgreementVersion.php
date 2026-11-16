<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Agreements;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/agreements/{agreementKey}/versions/new`: the form that publishes a new version of an
 * agreement (docs/design.md AGR-1, AGR-3, W-18): its text, which starts as the text people sign now, to
 * be changed, and whether signatures expire with time, which starts as the agreement says now, and so
 * with "no" chosen for one whose signatures never expire. The list opens it in a modal, and it is a page
 * of its own with script off.
 */
final readonly class ShowPublishAgreementVersion
{
    /**
     * @param  Agreements  $agreements  The agreement, from the list.
     * @param  ApiClient  $api  The version people sign now.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Agreements $agreements,
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $agreementKey  The agreement, from the path.
     *
     * @throws NotFoundHttpException For a key no agreement has.
     */
    public function __invoke(string $agreementKey): Response
    {
        $agreement = $this->agreements->find($agreementKey);
        if ($agreement instanceof Refusal) {
            return $this->pages->refusedPage($agreement, 'listAgreements', 'Publish a new version');
        }
        if ($agreement === null) {
            throw new NotFoundHttpException;
        }
        $current = $this->api->readAgreementVersion($agreementKey, (string) $agreement->currentVersion->number);
        if ($current instanceof Refusal) {
            return $this->pages->refusedPage($current, 'readAgreementVersion', 'Publish a new version');
        }

        return new Response($this->views->make('admin.agreements.publish', [
            'agreement' => $agreement,
            'currentText' => $current->text,
        ])->render());
    }
}
