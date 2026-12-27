<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Requirements\PersonRequirementList;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * What the certifications that entering requires ask of a person, and whether they meet each, as an include of
 * their read (API-25, CERT-15, MEM-22): the onboarding tool's read, naming no certification and no program.
 *
 * It is the first page of the list of a person's requirements naming nothing, at the list's own default size,
 * which listPersonRequirements goes on from. The include and the list are both built and paged in
 * {@see PersonRequirementsReader}, so the two never disagree. A caller the tool does not
 * open for is not given it, as the read refuses them.
 */
final readonly class PersonRequirementsInclude implements GrantedToSome, RecordInclude
{
    /**
     * @param  OnboardingReads  $onboarding  Whom the onboarding tool opens for.
     * @param  PersonRequirementsReader  $reader  The tool's read.
     */
    public function __construct(
        private OnboardingReads $onboarding,
        private PersonRequirementsReader $reader,
    ) {}

    /**
     * Whether the onboarding tool opens for the caller on the person, as the read asks before it reads.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        return $record instanceof Person && ! $this->onboarding->opener($caller, $record) instanceof Refusal;
    }

    /**
     * Its name: requirements.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::Requirements;
    }

    /**
     * The read's own permission, and its mine twin, which an instructor holds of a student.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersPersonListView, Permission::MembersPersonListMineView];
    }

    /**
     * It asks no reauthentication, as the read asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The read's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything, TokenScope::RolePowers];
    }

    /**
     * None: the read names no private class of a person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Whom the tool opens for and what the caller is shown; the certifications entering requires, their joined lists, the person's records each is met by, and the agreements and their versions.
     */
    #[\Override]
    public function statements(): int
    {
        return 16;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonRequirements';
    }

    /**
     * The list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The onboarding tool's read for entering, for a caller the tool opens for.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return PersonRequirementList|Refusal The first page, with the list's total; a refusal where the tool does not open for the caller, which leaves it out.
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): PersonRequirementList|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The requirements are an include of a person.');
        }
        $everyone = $this->onboarding->opener($caller, $record);

        $read = $everyone instanceof Refusal ? $everyone : $this->reader->onboarding($caller, $record, null, $everyone);

        return $read instanceof Refusal ? $read : $this->reader->page($read, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
