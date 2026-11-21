<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetCertificationPermissionsRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\CertificationPermissionsForm;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/certifications/{certificationId}/permissions`: set what a certification carries, whole
 * (`setCertificationPermissions`, docs/design.md PRM-3, PRM-5, PRM-7, CERT-2), the global admin
 * permission's alone, which asks for a reauthentication: the first answer may draw the dialog that
 * confirms it is you, and its one answer sends the kept form again. The form carries the idempotency key
 * its first step drew, and the sending after the reauthentication carries the same, so a second press and
 * a retry after an unsure answer each set it once (API-4). A refusal goes back to the form in the server's
 * words, with what was typed; done goes back to the certification's page, whose card of what it gives the
 * opener redraws (ShowCertification::GIVES).
 */
final readonly class SaveCertificationPermissions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A refusal of a form that cannot be sent.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The certification's page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the levels, the extra permissions, where they reach and the key.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.certifications.permissions', ['certificationId' => $certificationId]);
        $sent = CertificationPermissionsForm::read($request);
        if ($sent instanceof ShownRefusal) {
            $this->feedback->refused($sent, CertificationPermissionsForm::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setCertificationPermissions', CertificationPermissionsForm::FORM, $backTo);
        }
        $set = $this->api->setCertificationPermissions($certificationId, new SetCertificationPermissionsRequest($sent->levels, $sent->apart, $sent->within),
            $etag, FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, CertificationPermissionsForm::FORM));
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setCertificationPermissions', CertificationPermissionsForm::FORM, $backTo, ['certificationId' => $certificationId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.certifications.show', ['certificationId' => $certificationId]), 'The permissions of '.$set->name.' were saved.');
    }
}
