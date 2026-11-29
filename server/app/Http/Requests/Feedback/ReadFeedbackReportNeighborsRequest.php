<?php

declare(strict_types=1);

namespace App\Http\Requests\Feedback;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a feedback report's place in the list of feedback reports (docs/design.md ADM-1, ADM-19): the
 * list's own filters, each optional, as {@see FeedbackListFields} reads them for the list, and no page.
 */
#[Describes('Only the reports of this type.', field: 'type')]
#[Describes('Only the reports that stand so.', field: 'status')]
#[Describes('Only the reports sent from a page whose address holds this text, in any case.', field: 'page')]
#[Describes('Only the reports this person sent. An id that names nobody lists nothing.', field: 'senderId')]
#[Filter('type')]
#[Filter('status')]
#[Filter('page', reads: 'url')]
#[Filter('senderId', reads: 'sender')]
final class ReadFeedbackReportNeighborsRequest extends ApiRequest
{
    use FeedbackListFields;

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
