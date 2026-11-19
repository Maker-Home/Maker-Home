<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\EventGround\Attendance;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing a person's registrations for events (docs/design.md POR-8, EVT-21): every one where
 * no attendance is sent, or those with one attendance, a page at a time.
 */
#[Describes('Only registrations with this attendance: noShow keeps the person\'s no-shows, excused ones among them; attended keeps those checked in at a meeting. Every registration where left out.', field: 'attendance')]
#[Filter('attendance')]
final class ListPersonEventRegistrationsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'attendance' => ['sometimes', Rule::enum(Attendance::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The attendance asked for; null for every registration.
     */
    public function attendance(): ?Attendance
    {
        $attendance = $this->validated('attendance');

        return is_string($attendance) ? Attendance::from($attendance) : null;
    }
}
