<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateCertificationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/certifications`: the Create of a new certification's page (docs/design.md CERT-1, CERT-6,
 * CERT-15, createCertification, D317), and on to the new certification's page. A figure left empty is the
 * operation's own default; a validity left empty is one that never expires. The area and the courses are sent
 * only where the page drew their choice, and its requirements whole where it drew them
 * ({@see CertificationInput}). A figure that is not a whole number is refused on its field, and nothing is sent.
 * It is sent with the idempotency key the page drew, so a second press makes one. A person known not to be
 * allowed to make a certification is refused before anything is sent ({@see FormOutcome::notPermitted()}). A
 * refusal comes back to the new certification's page with what was typed. A press of "+ Add requirement" or a
 * row's Remove sent with script off saves nothing and draws the page again with one row more or less.
 */
#[AnswersWith(PageReason::OtherAddress)]
final readonly class CreateCertification
{
    /** The form's name on the certification's page and on a new one's, as its refusal names it. */
    public const string FORM = 'certification';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The new page, and the certification's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  CertificationScreen  $screen  Which groups the save reads.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed to make one.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private CertificationScreen $screen,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The new certification's page: its fields, the hidden fields of what it drew, and its key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.certifications.new');
        if ($this->access->knownNotPermitted('createCertification')) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $requirements = CertificationInput::requirements($request);
        $figures = CertificationInput::figures($request);
        if ($figures instanceof Refusal) {
            return $this->outcome->refused($request, $figures, 'createCertification', self::FORM, $backTo);
        }
        $reads = $this->screen->readsAtSave();
        $saved = $this->api->createCertification(new CreateCertificationRequest(
            FormInput::text($request, 'name'),
            FormInput::text($request, 'description'),
            CertificationInput::area($request, $reads['areas']),
            $figures['validityDays'],
            $figures['renewalOpensDays'] ?? Omitted::Field,
            $figures['renewableDaysAfterExpiry'] ?? Omitted::Field,
            CertificationInput::methods($request),
            CertificationInput::course($request, 'courseId', $reads['courses']),
            CertificationInput::course($request, 'refresherCourseId', $reads['courses']),
            FormInput::ticked($request, 'grantedByHand'),
            FormInput::ticked($request, 'removesFromCourseChannel'),
            $requirements,
        ), FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, self::FORM));
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, 'createCertification', self::FORM, $backTo);
        }

        return $this->outcome->to($this->urls->route('admin.certifications.show', ['certificationId' => $saved->id]));
    }
}
