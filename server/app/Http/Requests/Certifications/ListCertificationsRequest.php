<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;
use App\Support\Contract\ShownWith;

/**
 * The input of listing the certifications (CERT-1, MEM-22, ADM-1): words to search for in
 * the name; only those that are, or are not, required to enter; only those that carry any permission, or
 * none; each if wanted ({@see CertificationListFields}), and the page.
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
final class ListCertificationsRequest extends ApiRequest
{
    use CertificationListFields;
    use PagedRequest;

    /**
     * The search and the filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->listRules(),
            ...$this->pageRules(),
        ];
    }
}
