<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\PreviewCertificationPermissionsRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PermissionCatalogue;
use App\Support\Admin\CertificationPermissionsForm;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/certifications/{certificationId}/permissions/review`: the step before what a certification
 * carries is saved (docs/design.md PRM-7, CERT-2), as a role's review is: the server's preview of the set
 * (previewCertificationPermissions), how many hold it now and what they would gain and lose, by area, row
 * and single permission in the catalogue's words (listPermissions), beside what it would carry after saving. Its one
 * form sends the set as it was typed, with the key the form drew and the certification's version tag the
 * form was drawn with (App\Support\Admin\RecordTags), to the save
 * ({@see SaveCertificationPermissions}), which asks for the reauthentication. The step is drawn as a
 * form's own page, so the modal the form was opened in shows it. A refusal of the preview, or a form that
 * cannot be sent, goes back to the form in the server's words, with what was typed. Nothing is saved here.
 */
final readonly class ReviewCertificationPermissions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PermissionCatalogue  $catalogue  The grid the change is listed by.
     * @param  AdminAnswers  $answers  The page when the API refuses a read.
     * @param  FormOutcome  $outcome  Back to the form with a refusal.
     * @param  AdminFeedback  $feedback  A refusal of a form that cannot be sent.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PermissionCatalogue $catalogue,
        private AdminAnswers $answers,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The step.
     *
     * @param  Request  $request  The form, as typed, with the tag it was drawn with.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response|RedirectResponse
    {
        $backTo = $this->urls->route('admin.certifications.permissions', ['certificationId' => $certificationId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setCertificationPermissions', CertificationPermissionsForm::FORM, $backTo);
        }
        $sent = CertificationPermissionsForm::read($request);
        if ($sent instanceof ShownRefusal) {
            $this->feedback->refused($sent, CertificationPermissionsForm::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->answers->refusedPage($grid, 'listPermissions', 'Certification');
        }
        $sent = $sent->withinReach($grid);
        $preview = $this->api->previewCertificationPermissions($certificationId, new PreviewCertificationPermissionsRequest($sent->permissions, $sent->within));
        if ($preview instanceof Refusal) {
            return $this->outcome->refused($request, $preview, 'previewCertificationPermissions', CertificationPermissionsForm::FORM, $backTo);
        }
        $certification = $this->api->readCertification($certificationId);
        if ($certification instanceof Refusal) {
            return $this->answers->refusedPage($certification, 'readCertification', 'Certification');
        }

        return new Response($this->views->make('admin.certifications.permissionsReview', [
            'certification' => $certification,
            'sent' => $sent,
            'preview' => $preview,
            'grid' => $grid,
            'idempotencyKey' => FormInput::filled($request, IdempotencyKeys::FIELD) ?? '',
            'etag' => $etag,
        ])->render());
    }
}
