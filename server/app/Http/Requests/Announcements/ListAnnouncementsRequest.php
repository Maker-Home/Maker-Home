<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Enums\Announcements\AnnouncementStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the announcements (docs/design.md MSG-12): only those that stand one way, if wanted,
 * the scheduled or the ended ones only to a caller who reads every broadcast, and the page.
 */
#[Describes('Only announcements that stand so now: `scheduled` before its start, `current` from its start until its end, `ended` at its end or once retired. `current` is taken from anyone; `scheduled` and `ended` only from a caller who reads every broadcast, and from anyone else are refused with permissionMissing. Left out, every announcement to a caller who reads every broadcast; the current ones to anyone else, and to a visitor only those shown to everyone on the website. Each list is ordered by its start, the newest first.', field: 'status')]
#[Filter('status')]
final class ListAnnouncementsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(AnnouncementStatus::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only announcements that stand so; null for all.
     */
    public function status(): ?AnnouncementStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? AnnouncementStatus::from($status) : null;
    }
}
