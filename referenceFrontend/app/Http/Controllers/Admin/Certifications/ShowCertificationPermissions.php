<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\PermissionCatalogue;
use App\Support\Admin\CertificationPermissionsForm;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/{certificationId}/permissions`: the form of what a certification carries
 * (docs/design.md PRM-3, PRM-5, PRM-7, CERT-2), which its page opens in a modal: Within, where its
 * permissions reach, everywhere, its area or its course, above the permissions component, a tick box form
 * with Advanced. While the reach is its area or its course, a permission that can't be limited to that
 * type is drawn disabled, and All permissions always is, since a certification can't carry it. It reads
 * the certification (readCertification) and the catalogue (listPermissions). Its Review sends it to the step that shows what the change would do
 * ({@see ReviewCertificationPermissions}), and nothing is saved here. The form carries an idempotency key
 * ({@see IdempotencyKeys}) that the step passes on to the save, the one last sent where that sending's
 * outcome is not known. Only a holder of the global admin permission may save it, which the server
 * decides.
 */
final readonly class ShowCertificationPermissions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PermissionCatalogue  $catalogue  The grid.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PermissionCatalogue $catalogue,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response
    {
        $certification = $this->api->readCertification($certificationId);
        if ($certification instanceof Refusal) {
            return $this->answers->refusedPage($certification, 'readCertification', 'Certification');
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->answers->refusedPage($grid, 'listPermissions', $certification->name);
        }

        return new Response($this->views->make('admin.certifications.permissions', [
            'certification' => $certification,
            'grid' => $grid,
            'idempotencyKey' => $this->keys->forForm($request, CertificationPermissionsForm::FORM),
            'etag' => RecordTags::forForm($request, CertificationPermissionsForm::FORM, $certification->etag),
        ])->render());
    }
}
