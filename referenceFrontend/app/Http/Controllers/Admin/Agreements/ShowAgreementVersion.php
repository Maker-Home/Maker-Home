<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Agreements;
use App\Support\Admin\AgreementWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/agreements/{agreementKey}/versions/{versionNumber}`: one version of an agreement shown
 * whole (docs/design.md AGR-1): its name and number, when it took effect, whether it is the one people
 * sign now, and its exact text, one paragraph a line, with the way to the version before and after it.
 */
final readonly class ShowAgreementVersion
{
    /**
     * @param  Agreements  $agreements  The agreement's name and its current version, from the list.
     * @param  ApiClient  $api  The version.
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
     * @param  string  $versionNumber  The version's number, from the path.
     *
     * @throws NotFoundHttpException For a key no agreement has.
     */
    public function __invoke(string $agreementKey, string $versionNumber): Response
    {
        $agreement = $this->agreements->find($agreementKey);
        if ($agreement instanceof Refusal) {
            return $this->pages->refusedPage($agreement, 'listAgreements', 'Agreement');
        }
        if ($agreement === null) {
            throw new NotFoundHttpException;
        }
        $version = $this->api->readAgreementVersion($agreementKey, $versionNumber);
        if ($version instanceof Refusal) {
            return $this->pages->refusedPage($version, 'readAgreementVersion', $agreement->name);
        }

        return new Response($this->views->make('admin.agreements.version', [
            'agreement' => $agreement,
            'version' => $version,
            'paragraphs' => AgreementWords::paragraphs($version->text),
        ])->render());
    }
}
