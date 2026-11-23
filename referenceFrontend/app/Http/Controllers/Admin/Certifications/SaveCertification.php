<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCertificationRequest;
use App\ApiClient\CreateCertificationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RenewalMethod;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/certifications` and `PATCH /admin/certifications/{certificationId}`: define a certification
 * or save one edited (docs/design.md CERT-1, CERT-6, CERT-7, createCertification, changeCertification),
 * and go to its page. A figure left empty is the operation's own default for a new one; a validity left
 * empty is one that never expires. An edit sends the validity only where it changed, since a new figure
 * takes effect that day for every holder. The area and the courses are sent only where the form drew their
 * choice. A figure that is not a whole number is refused on its field, and nothing is sent. A new one is
 * sent with the idempotency key its form drew, so a second press defines one. An edit asks for a recent
 * reauthentication, so its first answer may draw the dialog that confirms it is you. Of a certification
 * that carries permissions, only a holder of the global admin permission changes how long it lasts or how
 * it is earned (PRM-7): the server refuses another's change, and the form draws that refusal in its words;
 * nothing on the form is disabled ahead.
 *
 * Its Requirements are sent whole, in their order, where the form drew them ({@see RequirementRows}), and
 * the rows sent are kept for the form's next drawing numbered as the operation numbers them, so that a
 * refusal of a row is drawn on that row. A press of "+ Add requirement" or a row's Remove sent with script
 * off saves nothing and draws the form again with one row more or one row less
 * ({@see FormOutcome::rowsChanged()}).
 *
 * An edit sends the documents it carries in the same call, whole, in the order of the positions sent, where
 * the form drew them and their ticks or their order changed (docs/design.md CNT-7, {@see CarriedDocuments}).
 * A steward of its area names only what it carries already and what they write: the server refuses any
 * other, and the refusal is drawn beside that document.
 */
final readonly class SaveCertification
{
    /** The form's name on its page. */
    public const string FORM = 'certification';

    /** The hidden field that says the form drew the choice of area. */
    public const string AREA_DRAWN = 'areaDrawn';

    /** The hidden field that says the form drew the choices of course. */
    public const string COURSES_DRAWN = 'coursesDrawn';

    /** The hidden field that carries the validity the edit form was drawn with. */
    public const string DRAWN_VALIDITY = 'drawnValidityDays';

    /** The fields that take a whole number of days, by the operation's name, as the form names them. */
    private const array DAY_FIELDS = ['validityDays', 'renewalOpensDays', 'renewableDaysAfterExpiry'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The certification's page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: `name`, `description`, `areaId`, the three figures, `renewalMethods[]`, `courseId`, `refresherCourseId`, `grantedByHand`, `requiresIdCheck`, `removesFromCourseChannel`, the rows of `requirements` with their hidden field, the hidden fields above, and an edit's tag it was drawn with.
     * @param  ?string  $certificationId  The certification edited, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $certificationId = null): RedirectResponse
    {
        $backTo = $certificationId === null ? $this->urls->route('admin.certifications.new') : $this->urls->route('admin.certifications.edit', ['certificationId' => $certificationId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $operation = $certificationId === null ? 'createCertification' : 'changeCertification';
        $requirements = Omitted::Field;
        if ($request->request->has(RequirementRows::DRAWN)) {
            $sent = RequirementRows::sent($request);
            $request->merge([RequirementRows::FIELD => $sent]);
            $requirements = RequirementRows::inputs($sent);
        }
        $figures = self::figures($request);
        if ($figures instanceof Refusal) {
            return $this->outcome->refused($request, $figures, $operation, self::FORM, $backTo);
        }
        $areaId = $request->request->has(self::AREA_DRAWN) ? FormInput::filled($request, 'areaId') : Omitted::Field;
        $courses = $request->request->has(self::COURSES_DRAWN);
        $courseId = $courses ? FormInput::filled($request, 'courseId') : Omitted::Field;
        $refresherCourseId = $courses ? FormInput::filled($request, 'refresherCourseId') : Omitted::Field;
        $methods = self::methods($request);
        $byHand = FormInput::ticked($request, 'grantedByHand');
        $idCheck = FormInput::ticked($request, 'requiresIdCheck');
        $removesFromChannel = FormInput::ticked($request, 'removesFromCourseChannel');
        if ($certificationId === null) {
            $saved = $this->api->createCertification(new CreateCertificationRequest(
                FormInput::text($request, 'name'),
                FormInput::text($request, 'description'),
                $areaId,
                $figures['validityDays'],
                $figures['renewalOpensDays'] ?? Omitted::Field,
                $figures['renewableDaysAfterExpiry'] ?? Omitted::Field,
                $methods,
                $courseId,
                $refresherCourseId,
                $byHand,
                $idCheck,
                $removesFromChannel,
                $requirements,
            ), FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, self::FORM));
        } else {
            $etag = RecordTags::sent($request);
            if ($etag === null) {
                return $this->outcome->untagged($request, $operation, self::FORM, $backTo);
            }
            $drawn = FormInput::sent($request, self::DRAWN_VALIDITY);
            $saved = $this->api->changeCertification($certificationId, new ChangeCertificationRequest(
                FormInput::text($request, 'name'),
                FormInput::text($request, 'description'),
                $areaId,
                $drawn !== null && $drawn === (string) ($figures['validityDays'] ?? '') ? Omitted::Field : $figures['validityDays'],
                $figures['renewalOpensDays'] ?? Omitted::Field,
                $figures['renewableDaysAfterExpiry'] ?? Omitted::Field,
                $methods,
                $courseId,
                $refresherCourseId,
                $byHand,
                $idCheck,
                $removesFromChannel,
                $requirements,
                CarriedDocuments::toSend($request) ?? Omitted::Field,
            ), $etag);
        }
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, $operation, self::FORM, $backTo, $certificationId === null ? null : ['certificationId' => $certificationId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.certifications.show', ['certificationId' => $saved->id]),
            $certificationId === null ? $saved->name.' defined.' : $saved->name.' saved.');
    }

    /**
     * The three figures typed, each a whole number of days or null where left empty; a refusal on the
     * fields that are not whole numbers.
     *
     * @param  Request  $request  The form.
     * @return array{validityDays: ?int, renewalOpensDays: ?int, renewableDaysAfterExpiry: ?int}|Refusal
     */
    private static function figures(Request $request): array|Refusal
    {
        $figures = ['validityDays' => null, 'renewalOpensDays' => null, 'renewableDaysAfterExpiry' => null];
        $faults = [];
        foreach (self::DAY_FIELDS as $field) {
            $typed = FormInput::filled($request, $field);
            if ($typed === null) {
                continue;
            }
            if (preg_match('/^\d{1,5}$/', $typed) !== 1) {
                $faults[$field] = 'Give a whole number of days.';

                continue;
            }
            $figures[$field] = (int) $typed;
        }
        if ($faults !== []) {
            return new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what you entered is not right.', 'The frontend could not send a figure that is not a whole number of days.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return $figures;
    }

    /**
     * The ways of renewal ticked, each once, as the operation takes them; one this frontend does not know
     * is not sent.
     *
     * @param  Request  $request  The form.
     * @return list<RenewalMethod>
     */
    private static function methods(Request $request): array
    {
        $methods = [];
        foreach (FormInput::values($request, 'renewalMethods') as $value) {
            $method = RenewalMethod::tryFrom($value);
            if ($method !== null && ! in_array($method, $methods, true)) {
                $methods[] = $method;
            }
        }

        return $methods;
    }
}
