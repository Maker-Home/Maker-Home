<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\AccessCards\AccessCard;
use App\Models\AccessCards\AccessCard as AccessCardRecord;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's access cards as an include of their read (docs/design.md API-25, R577, ACC-6): the first page
 * of the list of their cards, newest first, unassigned ones included, fifty to a page, which is the list's
 * own default page. listAccessCards goes on from it. Both build their page here, so a page and its cursor
 * are the same wherever they are read. Never a card's number.
 */
final readonly class AccessCardsInclude implements RecordInclude
{
    /**
     * @param  AccessCards  $cards  The cards.
     */
    public function __construct(private AccessCards $cards) {}

    /**
     * One page of the person's cards, newest first, each with who assigned it.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<AccessCard>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $cards = $this->cards->page($person, $page);
        if ($cards instanceof Refusal) {
            return $cards;
        }
        $owner = $person->publicId();
        $assigners = $this->cards->assignersOf($cards->items);
        $keys = $this->cards->assigningKeysOf($cards->items);

        return $cards->withItems(array_map(static fn (AccessCardRecord $card): AccessCard => AccessCard::of(
            $card,
            $owner,
            $card->assigned_by_person_id === null ? null : ($assigners[$card->assigned_by_person_id] ?? null),
            $card->assigned_by_integration_key_id === null ? null : ($keys[$card->assigned_by_integration_key_id] ?? null),
        ), $cards->items));
    }

    /**
     * Its name: accessCards.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::AccessCards;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessCardView, Permission::AccessAccessCardMineView];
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
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Two statements read the page: the cards, one more than the size, and the people who assigned them. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 4;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listAccessCards';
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
     * The first page of the person's cards, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<AccessCard>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The access cards are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
