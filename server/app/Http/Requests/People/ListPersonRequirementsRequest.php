<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;
use Illuminate\Validation\Validator;

/**
 * The input of listing what some certifications require of a person (CERT-15, MEM-22, API-5): the
 * certifications, by their ids with a comma between, one to ten, each once; or none, for what the onboarding
 * tool grants, with the program it is opened for where it is opened for one. Not both. Then the page.
 */
#[Describes('The certifications whose requirements are read, by their ids with a comma between, one to ten, each once, as `Kq7m8sHd,Lr8nAy3O`. Their requirements are answered in the order the certifications are sent, each under each certification. An id named twice is refused with invalidArgument, and one the caller may not grant to this person, or that names no certification in use, with unknownReference. Left out, the read is the onboarding tool\'s: the certifications are those the tool grants, those that entering requires or, with programId, those the program grants, and each requirement is answered once.', field: 'certificationId', checkedBeyondRules: true)]
#[Describes('Only without certificationId: the program the onboarding tool is opened for, whose certifications are read. A program not in use, or one through which the caller does not reach the person, is refused with unknownReference.', field: 'programId', checkedBeyondRules: true)]
#[Filter('certificationId', reads: 'certifications')]
#[Filter('programId', shownWith: new ShownWith(Permission::MembersPersonListView, Permission::MembersPersonListMineView))]
final class ListPersonRequirementsRequest extends ApiRequest
{
    use PagedRequest;

    /** The most certifications read at once. */
    public const int MOST = 10;

    /** The field that names them. */
    public const string FIELD = 'certificationId';

    /** The field that names the program the onboarding tool is opened for. */
    public const string PROGRAM = 'programId';

    /** What one id looks like. */
    private const string ID = '[A-Za-z0-9]{'.PublicId::LENGTH.'}';

    /**
     * The certifications or the program, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            self::FIELD => ['sometimes', 'string', 'regex:/^'.self::ID.'(?:,'.self::ID.'){0,'.(self::MOST - 1).'}$/'],
            self::PROGRAM => ['sometimes', 'string', ProgramFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The checks the rules cannot state: each certification is named once, and a program only where none is.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $sent = $this->input(self::FIELD);
        $both = $this->has(self::FIELD) && $this->has(self::PROGRAM);

        return [
            self::FIELD => static function (Validator $validator) use ($sent): void {
                $ids = is_string($sent) ? explode(',', $sent) : [];
                if (count($ids) !== count(array_unique($ids))) {
                    $validator->errors()->add(self::FIELD, 'Each certification is named once.');
                }
            },
            self::PROGRAM => static function (Validator $validator) use ($both): void {
                if ($both) {
                    $validator->errors()->add(self::PROGRAM, 'Name a program only where no certification is named.');
                }
            },
        ];
    }

    /**
     * The certifications' ids, in the order sent; null where none is named, and the read is the onboarding tool's.
     *
     * @return ?list<string>
     */
    public function certificationIds(): ?array
    {
        $sent = $this->validated(self::FIELD);

        return is_string($sent) ? explode(',', $sent) : null;
    }

    /**
     * The program the onboarding tool is opened for; null for none.
     */
    public function programId(): ?string
    {
        $sent = $this->validated(self::PROGRAM);

        return is_string($sent) ? $sent : null;
    }
}
