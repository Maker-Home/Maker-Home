<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications`: the Certifications page (docs/design.md CERT-1, ADM-1): a page of the API's
 * list (listCertifications), by name, deleted ones among them, which keeps to the certifications the
 * caller's limits reach. Each row names the certification, which opens its page, the area it is managed
 * from, how long a period lasts, whether it may be granted by hand and its status. New certification is
 * drawn where the person may manage certifications. One call.
 */
final readonly class ListCertifications
{
    /** The page's title. */
    public const string TITLE = 'Certifications';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $certifications = $this->api->listCertifications(cursor: $cursor);
        if ($certifications instanceof Refusal) {
            return $this->pages->refusedPage($certifications, 'listCertifications', self::TITLE);
        }

        return new Response($this->views->make('admin.certifications.index', [
            'certifications' => $certifications,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::CertificationsCertificationManage),
        ])->render());
    }
}
