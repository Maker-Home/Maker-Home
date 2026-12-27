<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;
use App\Support\Contract\ShownWith;

/**
 * The input of a certification's place in the list of certifications (ADM-1, CERT-1): the
 * list's own search and filters, each optional, as {@see CertificationListFields} reads them for the list,
 * and no page.
 */
#[Describes('Words to find in the name, case ignored. A certification is listed where every word is found.', field: 'search')]
#[Describes('Only certifications that are, or are not, required to enter: marked as required by an area with no area above it.', field: 'requiredToEnter')]
#[Describes('`true` for only the certifications that carry any permission, `false` for only those that carry none. Left out for both.', field: 'carriesPermissions')]
#[Filter('search', reads: 'name')]
#[Filter('requiredToEnter', shownWith: new ShownWith(Permission::CertificationsCertificationView))]
#[Describes('Only the certifications that carry this document, by its id. An id that names no document, or one the caller may not read, lists none.', field: 'documentId')]
#[Filter('carriesPermissions', reads: 'permissions')]
#[Filter('documentId', reads: 'documents')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ReadCertificationNeighborsRequest extends ApiRequest
{
    use CertificationListFields;

    /**
     * The list's search and filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
