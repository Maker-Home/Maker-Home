<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestAnswer;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The signature requests made for a person as an include of their read (docs/design.md API-25, MEM-22,
 * AGR-6): the first page of the list of the requests made for them at onboarding, never a class's, newest
 * first, fifty to a page, which is the list's own default page. listPersonSignatureRequests goes on from
 * it. Both build their page here, so a page and its cursor are the same wherever they are read. Never a
 * code's secret.
 */
final readonly class PersonSignatureRequestsInclude implements RecordInclude
{
    /**
     * @param  SignatureRequests  $requests  The requests.
     * @param  SignatureRequestAnswers  $answers  The answer of each.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestAnswers $answers,
    ) {}

    /**
     * One page of the requests made for the person, newest first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<SignatureRequestAnswer>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $found = $this->requests->pageOfPerson($person, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->answers->of($found->items));
    }

    /**
     * Its name: signatureRequests.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::SignatureRequests;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersSignatureRequestView];
    }

    /**
     * It asks no reauthentication.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: its list names no private class of the person.
     */
    #[\Override]
    public function namesClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements that read the page, whatever the number of requests, of the admins who made them and
     * of the agreements they ask: the requests, one more than the size; for where each stands the
     * signatures, the person, the agreements, the person's standing in all of them, the newest codes, the
     * makers' suspensions and who holds the permission by a role, and which certifications may give it,
     * with two more for their holders where any does;
     * and for the answers the people, the
     * agreements, their current versions, the versions signed, and who still signs each agreement, its
     * versions and the person's signatures. For a person with neither a date of birth nor a stated age, the
     * place a plan gave them is read once more each time their standing is. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 24;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function continuedBy(): string
    {
        return 'listPersonSignatureRequests';
    }

    /**
     * Fifty, the list's own default page.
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
     * The first page of the requests made for the person, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<SignatureRequestAnswer>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function give(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The signature requests are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
