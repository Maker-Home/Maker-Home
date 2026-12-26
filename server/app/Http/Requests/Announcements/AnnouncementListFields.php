<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Enums\Announcements\AnnouncementState;
use App\Http\Requests\RetiredFilter;
use Illuminate\Validation\Rule;

/**
 * The field that says which announcements the list keeps (MSG-12, ADM-1): only those that stand
 * one way, if wanted, and whether the retired ones alone.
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
            'state' => ['sometimes', Rule::enum(AnnouncementState::class)],
            ...RetiredFilter::rules(),
        ];
    }

    /**
     * Only announcements that stand so; null for all.
     */
    public function state(): ?AnnouncementState
    {
        $status = $this->validated('state');

        return is_string($status) ? AnnouncementState::from($status) : null;
    }

    /**
     * Whether the retired announcements alone are asked for; false for those not retired.
     */
    public function retired(): bool
    {
        return RetiredFilter::of($this);
    }
}
