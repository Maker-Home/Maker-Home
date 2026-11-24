<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\ShownWith;

/**
 * The input of listing the classes one instructor taught (docs/design.md INS-7): the year, where asked,
 * and the page.
 */
#[Describes('Only the classes whose attendance was submitted in this calendar year, in the organization\'s time zone; this year when left out.', field: 'year')]
#[Filter('year', shownWith: new ShownWith(Permission::MoneyInstructorEarningView, Permission::MoneyInstructorEarningMineView))]
final class ListPersonTaughtEventsRequest extends ApiRequest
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
            'year' => ['sometimes', 'integer', 'min:'.ReadPersonInstructorPayRequest::FIRST_YEAR, 'max:'.ReadPersonInstructorPayRequest::LAST_YEAR],
            ...$this->pageRules(),
        ];
    }

    /**
     * The year asked for; null where none was sent.
     */
    public function year(): ?int
    {
        $value = $this->validated('year');

        return is_numeric($value) ? (int) $value : null;
    }
}
