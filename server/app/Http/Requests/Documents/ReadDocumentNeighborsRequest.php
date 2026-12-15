<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of a document's place in the list of documents (docs/design.md ADM-1, CNT-1, CNT-7): the list's own
 * filters, each optional, as {@see DocumentListFields} reads them for the list, and no page.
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
final class ReadDocumentNeighborsRequest extends ApiRequest
{
    use DocumentListFields;

    /**
     * The list's filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
