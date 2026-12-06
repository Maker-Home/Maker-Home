<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of an announcement's place in the list of announcements (docs/design.md ADM-1, MSG-12): the list's
 * own filter, optional, as {@see AnnouncementListFields} reads it for the list, and no page.
 */
#[Describes('Only announcements that stand so now: `scheduled` before its start, `current` from its start until its end, `ended` at its end. A retired one is asked by `retired`, which only a caller who reads every broadcast may send. `current` is taken from anyone; `scheduled` and `ended` only from a caller who reads every broadcast, and from anyone else are refused with permissionMissing. Left out, every announcement to a caller who reads every broadcast; the current ones to anyone else, and to a visitor only those shown to everyone on the website.', field: 'status')]
#[Filter('status')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ReadAnnouncementNeighborsRequest extends ApiRequest
{
    use AnnouncementListFields;

    /**
     * The list's filter.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
