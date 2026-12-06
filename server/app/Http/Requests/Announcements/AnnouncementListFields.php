<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Enums\Announcements\AnnouncementStatus;
use App\Http\Requests\RetiredFilter;
use Illuminate\Validation\Rule;

/**
 * The field that says which announcements the list keeps (docs/design.md MSG-12, ADM-1): only those that stand
 * one way, if wanted, as the list and an announcement's place in it both read it.
 */
trait AnnouncementListFields
{
    /**
     * The rule of the filter.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(AnnouncementStatus::class)],
            ...RetiredFilter::rules(),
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

    /**
     * Whether the retired announcements alone are asked for; false for those not retired.
     */
    public function retired(): bool
    {
        return RetiredFilter::of($this);
    }
}
