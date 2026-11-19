<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\ListCertificationsRequest;
use App\Http\Resources\Certifications\Certification;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationLimits;
use App\Services\Certifications\Certifications;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the certifications (docs/design.md CERT-1, PRM-5): every one the caller may see, deleted ones
 * included, by name, each with its figures, its courses and the area it is managed from. The
 * Certifications page reads it, and so does the form that grants one. An area's steward is given those
 * managed from their own area and every area inside it alone, and an instructor for their own classes
 * those their course grants or refreshes. It keeps, if asked, to those required to enter, as the
 * onboarding tool asks to name what its last step grants.
 */
final readonly class ListCertifications
{
    /**
     * @param  Certifications  $certifications  The certifications.
     * @param  CertificationLimits  $limits  What a limited caller reaches.
     * @param  CertificationAnswers  $answers  Each row.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationLimits $limits,
        private CertificationAnswers $answers,
    ) {}

    /**
     * One page of the certifications.
     *
     * @param  ListCertificationsRequest  $request  The filter and the page.
     * @return Page<Certification>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListCertificationsRequest $request): Page|Refusal
    {
        $page = $this->certifications->page($request->page(), $this->limits->reach(Caller::of($request), Permission::CertificationsCertificationView), $request->requiredToEnter());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->certifications($page->items), $page->nextCursor);
    }
}
