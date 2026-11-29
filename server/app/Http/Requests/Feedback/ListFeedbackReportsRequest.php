<?php

declare(strict_types=1);

namespace App\Http\Requests\Feedback;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing feedback reports (docs/design.md ADM-19): only those of one type, of one status,
 * sent from a page whose address holds some text, or sent by one person, as {@see FeedbackListFields} reads
 * them, a page at a time.
 */
#[Describes('Only the reports of this type.', field: 'type')]
#[Describes('Only the reports that stand so.', field: 'status')]
#[Describes('Only the reports sent from a page whose address holds this text, in any case.', field: 'page')]
#[Describes('Only the reports this person sent. An id that names nobody lists nothing.', field: 'senderId')]
#[Filter('type')]
#[Filter('status')]
#[Filter('page', reads: 'url')]
#[Filter('senderId', reads: 'sender')]
final class ListFeedbackReportsRequest extends ApiRequest
{
    use FeedbackListFields;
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
