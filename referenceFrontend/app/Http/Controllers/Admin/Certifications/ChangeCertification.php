<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCertificationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\PreviewCertificationPermissionsRequest;
use App\ApiClient\Refusal;
use App\ApiClient\SetCertificationPermissionsRequest;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\CertificationPermissionsForm;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Permissions\PermissionGrid;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/certifications/{certificationId}`: the Save of a certification's page, which is its form
 * (docs/design.md CERT-1, CERT-2, CERT-6, CERT-7, CERT-15, PRM-3, PRM-7, D317), and the Save of the review
 * that page's Save leads to where what it carries changed. Each call goes only where its group was typed
 * otherwise than the page drew it, and nothing is called where nothing was ({@see CertificationScreen}
 * decides which group a save reads).
 *
 * - Where only the certification's own fields changed (its name, description, area, figures, ways of
 *   renewal, courses, by hand, the course's channel, its requirements and its documents), they are sent in
 *   one changeCertification call with the tag the page was drawn with ({@see CertificationInput}, CNT-7).
 * - Where what it carries changed (its permissions, where they reach), nothing is saved: the answer is the
 *   review ({@see review()}), which shows what holders would gain and lose and carries the whole form as
 *   typed, with the key the page drew, which the page keeps after an answer whose outcome was not known (API-4). Its Save sends it here again, marked {@see REVIEWED}: setCertificationPermissions first, with the
 *   key the review drew, then changeCertification where a field changed too, with the tag the first call
 *   answered ({@see SeveralCallSave}). Its Go back without saving ({@see BACK}) draws the page again with
 *   what was typed, and saves nothing.
 *
 * Both operations ask the person to confirm it is them: the first call's refusal draws the kit's dialog
 * over the page; its Cancel draws the page with what was typed, and its answer sends the kept form once.
 * A group the person is known not to be allowed is refused before anything is sent
 * ({@see FormOutcome::notPermitted()}), and only where the token was read. A figure that is not a whole
 * number is refused on its field before anything is sent. A refusal comes back to the page, the list it was
 * opened from kept, at its field, with what was typed; where the second call is refused after the first
 * saved, the page says which. Of a certification that carries permissions, only a holder of the global
 * admin permission changes how long it lasts or how it is earned (PRM-7): the server refuses another's
 * change in its words. A press of "+ Add requirement" or a row's Remove sent with script off saves nothing
 * and draws the page again with one row more or less.
 */
final readonly class ChangeCertification
{
    /** The field the review's form carries, which says the change was reviewed. */
    public const string REVIEWED = 'reviewed';

    /** The name of the review's button that goes back to the page without saving. */
    public const string BACK = 'back';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The certification's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CertificationScreen  $screen  Which groups the save reads.
     * @param  RefusalsForPeople  $refusals  A refusal after a call saved, as the page shows it.
     * @param  PermissionCatalogue  $catalogue  What a reach can carry, and the words of the review.
     * @param  IdempotencyKeys  $keys  The key of the permissions' save.
     * @param  AdminAnswers  $answers  The page when a read of the review is refused.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CertificationScreen $screen,
        private RefusalsForPeople $refusals,
        private PermissionCatalogue $catalogue,
        private IdempotencyKeys $keys,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * Send it, or draw the review.
     *
     * @param  Request  $request  The page's form, or the review's.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response|RedirectResponse
    {
        $page = $this->urls->route('admin.certifications.show', ['certificationId' => $certificationId, ...OpenedFrom::keptOrSent($request)]);
        $form = CreateCertification::FORM;
        if ($request->request->has(self::BACK)) {
            $request->replace($request->except([self::BACK, self::REVIEWED]));

            return $this->outcome->shownAgain($request, $form, $page);
        }
        $rows = $this->outcome->rowsChanged($request, $form, $page);
        if ($rows !== null) {
            return $rows;
        }
        $reads = $this->screen->readsAtSave();
        $gridChanged = CertificationPermissionsForm::changed($request);
        // A group drawn closed sends nothing, not even what it was drawn with, so it changed nothing.
        $fieldsChanged = $request->request->has(CertificationInput::DRAWN)
            && (CertificationInput::digest($request) !== FormInput::text($request, CertificationInput::DRAWN) || CarriedDocuments::toSend($request) !== null);
        if (! $gridChanged && ! $fieldsChanged) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        if (($fieldsChanged && ! $reads['fields']) || ($gridChanged && ! $reads['grid'])) {
            return $this->outcome->notPermitted($request, $form, $page);
        }
        $figures = CertificationInput::figures($request);
        if ($figures instanceof Refusal) {
            return $this->outcome->refused($request, $figures, 'changeCertification', $form, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeCertification', $form, $page);
        }
        $carried = null;
        if ($gridChanged) {
            $carried = CertificationPermissionsForm::read($request);
            if ($carried instanceof ShownRefusal) {
                return $this->outcome->refusedShown($request, $carried, $form, $page);
            }
            $grid = $this->catalogue->grid();
            if ($grid instanceof Refusal) {
                return $this->outcome->refused($request, $grid, 'listPermissions', $form, $page);
            }
            $carried = $carried->withinReach($grid);
            if (! $request->request->has(self::REVIEWED)) {
                return $this->review($request, $certificationId, $carried, $grid, $page);
            }
        }

        $save = new SeveralCallSave($etag, ($carried === null ? 0 : 1) + ($fieldsChanged ? 1 : 0));
        $name = null;
        if ($carried !== null) {
            $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, CreateCertification::FORM);
            $refused = $save->call(function (string $tag) use ($certificationId, $carried, $key, &$name): Refusal|string {
                $set = $this->api->setCertificationPermissions($certificationId, new SetCertificationPermissionsRequest($carried->permissions, $carried->within), $tag, $key);
                if ($set instanceof Refusal) {
                    return $set;
                }
                $name = $set->name;

                return $set->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'setCertificationPermissions', $certificationId, $page);
            }
        }
        if ($fieldsChanged) {
            $refused = $save->call(function (string $tag) use ($request, $certificationId, $figures, $reads, &$name): Refusal|string {
                $drawn = FormInput::sent($request, CertificationInput::DRAWN_VALIDITY);
                $changed = $this->api->changeCertification($certificationId, new ChangeCertificationRequest(
                    FormInput::text($request, 'name'),
                    FormInput::text($request, 'description'),
                    CertificationInput::area($request, $reads['areas']),
                    $drawn !== null && $drawn === (string) ($figures['validityDays'] ?? '') ? Omitted::Field : $figures['validityDays'],
                    $figures['renewalOpensDays'] ?? Omitted::Field,
                    $figures['renewableDaysAfterExpiry'] ?? Omitted::Field,
                    CertificationInput::methods($request),
                    CertificationInput::course($request, 'courseId', $reads['courses']),
                    CertificationInput::course($request, 'refresherCourseId', $reads['courses']),
                    FormInput::ticked($request, 'grantedByHand'),
                    FormInput::ticked($request, 'removesFromCourseChannel'),
                    CertificationInput::requirements($request),
                    CarriedDocuments::toSend($request) ?? Omitted::Field,
                ), $tag);
                if ($changed instanceof Refusal) {
                    return $changed;
                }
                $name = $changed->name;

                return $changed->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'changeCertification', $certificationId, $page);
            }
        }

        return $this->outcome->done($request, $page, ($name ?? 'The certification').' saved.');
    }

    /**
     * Where a call was refused: back to the page with the refusal at its field, saying what saved where an
     * earlier call did, or through the dialog that confirms it is you where the refusal asks it.
     *
     * @param  Request  $request  The form.
     * @param  SeveralCallSave  $save  The save so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation that refused.
     * @param  string  $certificationId  The certification.
     * @param  string  $page  The certification's page.
     */
    private function refused(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $certificationId, string $page): RedirectResponse
    {
        return $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), CreateCertification::FORM, $page)
            ?? $this->outcome->refused($request, $refused, $operation, CreateCertification::FORM, $page, ['certificationId' => $certificationId]);
    }

    /**
     * The review a Save leads to where what the certification carries changed, before anything is saved
     * (PRM-7): the server's preview of the set (previewCertificationPermissions), how many hold it now and
     * what they would gain and lose, by area, row and single permission in the catalogue's words, what was
     * ticked that the reach can't carry, and what it would carry after saving; beside the name as it stands
     * and as typed. Its one form carries the whole of the page's form as it was typed, with the key the
     * page sent, which the page keeps after an answer whose outcome was not known, so a second press sets them once. A refusal of the preview goes back to the
     * page in the server's words with what was typed.
     *
     * @param  Request  $request  The page's form.
     * @param  string  $certificationId  The certification.
     * @param  CertificationPermissionsForm  $carried  What it would carry, within its reach.
     * @param  PermissionGrid  $grid  The catalogue.
     * @param  string  $page  The certification's page.
     */
    private function review(Request $request, string $certificationId, CertificationPermissionsForm $carried, PermissionGrid $grid, string $page): Response|RedirectResponse
    {
        $preview = $this->api->previewCertificationPermissions($certificationId, new PreviewCertificationPermissionsRequest($carried->permissions, $carried->within));
        if ($preview instanceof Refusal) {
            return $this->outcome->refused($request, $preview, 'previewCertificationPermissions', CreateCertification::FORM, $page);
        }
        $certification = $this->api->readCertification($certificationId);
        if ($certification instanceof Refusal) {
            return $this->answers->refusedPage($certification, 'readCertification', 'Certification');
        }

        return new Response($this->views->make('admin.certifications.review', [
            'certification' => $certification,
            'name' => FormInput::text($request, 'name'),
            'carried' => $carried,
            'preview' => $preview,
            'grid' => $grid,
            // The form alone: the list the page was opened from stays in the action's own query.
            'typed' => array_diff_key($request->request->all(), array_flip(['_token', '_method', IdempotencyKeys::FIELD, self::REVIEWED, self::BACK])),
            'idempotencyKey' => FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, CreateCertification::FORM),
            'action' => $page,
        ])->render());
    }
}
