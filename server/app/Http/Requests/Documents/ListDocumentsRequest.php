<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the documents (docs/design.md CNT-1, CNT-2, CNT-7): only those listed in the menu, or only
 * those not; only those that must be signed, or only those that need not; only those a course or a certification
 * carries, in its order; a page at a time.
 */
#[Describes('`true` for only the documents listed on the portal\'s Documents list, `false` for only those that are not, a retired document among them. Left out for both.', field: 'inMenu')]
#[Describes('`true` for only the documents that must be signed, the agreements, `false` for only those that need not be. Left out for both.', field: 'signing')]
#[Describes('The id of a course: only the documents it carries, in the order the course shows them. An id that names no course lists none.', field: 'courseId')]
#[Describes('The id of a certification: only the documents it carries, in the order the certification shows them. An id that names no certification lists none.', field: 'certificationId')]
#[Filter('inMenu')]
#[Filter('signing')]
final class ListDocumentsRequest extends ApiRequest
{
    use PagedRequest;

    /** What a public id is. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'inMenu' => ['sometimes', new QueryBoolean],
            'signing' => ['sometimes', new QueryBoolean],
            'courseId' => ['sometimes', 'string', self::ID_PATTERN],
            'certificationId' => ['sometimes', 'string', self::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only the documents listed in the menu, or only those not; null for both.
     */
    public function inMenu(): ?bool
    {
        return $this->yesOrNo('inMenu');
    }

    /**
     * Only the documents that must be signed, or only those that need not; null for both.
     */
    public function signing(): ?bool
    {
        return $this->yesOrNo('signing');
    }

    /**
     * Only the documents a course carries, by the course's id; null for any.
     */
    public function courseId(): ?string
    {
        $id = $this->validated('courseId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only the documents a certification carries, by the certification's id; null for any.
     */
    public function certificationId(): ?string
    {
        $id = $this->validated('certificationId');

        return is_string($id) ? $id : null;
    }

    /**
     * A filter that keeps the records that say yes, or those that say no, as validated; null where it was not sent.
     *
     * @param  string  $field  The filter.
     */
    private function yesOrNo(string $field): ?bool
    {
        $value = $this->validated($field);

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
