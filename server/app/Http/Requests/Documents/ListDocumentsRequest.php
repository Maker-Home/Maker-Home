<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of listing the documents (docs/design.md CNT-1, CNT-2, CNT-7): only those listed in the menu, or only
 * those not; only those that must be signed, or only those that need not; only those a program or a certification
 * carries, in its order; a page at a time.
 */
#[Describes('`true` for only the documents listed on the portal\'s Documents and links list, `false` for only those that are not. Left out for both.', field: 'inMenu')]
#[Describes('`true` for only the documents that must be signed, the agreements, `false` for only those that need not be. Left out for both.', field: 'signing')]
#[Describes('The id of a program: only the documents it carries, in the order the program shows them. An id that names no program lists none.', field: 'programId')]
#[Describes('The id of a certification: only the documents it carries, in the order the certification shows them. An id that names no certification lists none.', field: 'certificationId')]
#[Filter('inMenu')]
#[Filter('signing')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ListDocumentsRequest extends ApiRequest
{
    use DocumentListFields;
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
