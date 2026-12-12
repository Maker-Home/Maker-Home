<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\People\ChildrenPendingSignIn;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Reference;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The access cards (docs/design.md ACC-6, ACC-18, D195, D273, NTF-9, MEM-14): the one place a card is
 * assigned, replaced, unassigned, listed and found.
 *
 * Assigning takes one lock for every assignment until its transaction ends, so the check that a card is
 * assigned to nobody cannot be raced, and the database holds the same rule by a unique index on the
 * digest of the cards not unassigned: of two assignments of one card at once, one is made and the other
 * refused. A card assigned to the same person already is answered as it stands, so a repeat does nothing
 * twice; a card it names as replaced is unassigned all the same. Replacing is assigning a card that names
 * one of the person's cards, which is unassigned in the same transaction, read under its row's lock, so a
 * replacement beside an unassign of the same card unassigns it once. A person may hold several cards, and assigning one unassigns no other. The person is
 * told of each assignment and each unassignment through its hook, on every channel they have.
 *
 * A card an import brings is assigned here, as any other is, with the link of the source's record that
 * brought it kept on the card.
 *
 * Whose a scanned text is ({@see holderAt()}) is one read by the digest, whatever the text's shape. It
 * decides nothing about access. A card's number is in no answer, no log line, no hook and no exception's
 * message: the log names a card by its id.
 */
final readonly class AccessCards
{
    /** The name a card is listed by where none is given. */
    public const string DEFAULT_NAME = 'Card';

    /** The lock every assignment takes, and a change over every card's digest. */
    public const string LOCK = 'accessCards.assign';

    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How long assigning waits for another assignment, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The lock while assigning.
     * @param  AccessCardNumbers  $numbers  The number's digest and its encryption.
     * @param  ChildrenPendingSignIn  $children  Whether a person is a child who has never signed in.
     * @param  HookAnnouncer  $hooks  Announces each assignment and unassignment.
     * @param  CursorPager  $pager  Pages a person's cards.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Says that a card was assigned or unassigned, by its id.
     * @param  AssignedByColumn  $assignedBy  Whether a card keeps who assigned it yet.
     * @param  KeyColumns  $keyColumns  Writes who assigned a card: a person, or an integration key.
     * @param  IntegrationKeyService  $keys  The public id of the key that assigned a card.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private AccessCardNumbers $numbers,
        private ChildrenPendingSignIn $children,
        private HookAnnouncer $hooks,
        private CursorPager $pager,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private AssignedByColumn $assignedBy,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * Assign a card to a person, replacing one of theirs where one is named. The caller has its actor set.
     * Who assigned it is kept with it, once the column is there ({@see AssignedByColumn}): a person, or an
     * integration key, in a pair of columns of which at most one is set.
     *
     * @param  Person  $person  Whose it is to be.
     * @param  AccessCardNumber  $number  The card's number.
     * @param  ?string  $name  What it is listed by, 1 to 100 characters; the default where null.
     * @param  ?string  $replacementFor  The public id of the person's card it replaces; null for none.
     * @param  ActedBy  $assignedBy  Who assigns it: a person, an integration key, or the system where
     *                               nobody calls.
     * @param  ?int  $importLinkId  The link of the import source's record that brings it, kept on a card
     *                              made; null for a card assigned here.
     * @param  ?string  $importField  The import's field of that record its number was in, kept beside the
     *                                link; null for a card assigned here.
     * @return AccessCard|Refusal The card, or the one already assigned to the person with this number; or a
     *                            refusal: `signInNotSetUp` for a child on a plan who has never signed in,
     *                            `unknownReference` where the card to replace is none of the person's,
     *                            `accessCardTaken` where the card is assigned to another person.
     *
     * @throws \RuntimeException When another assignment holds the lock past the wait.
     */
    public function assign(Person $person, AccessCardNumber $number, ?string $name, ?string $replacementFor, ActedBy $assignedBy, ?int $importLinkId = null, ?string $importField = null): AccessCard|Refusal
    {
        if ($this->children->isPendingSignIn($person)) {
            return new Refusal(RefusalCode::SignInNotSetUp, 'This person has not set up their own way to sign in yet, so they are given no card. They come in with their parent until they do.', 'The person is a child on a plan who has never signed in, and is given no card (D273).');
        }
        $replaced = null;
        if ($replacementFor !== null) {
            $replaced = $this->ofPerson($person, $replacementFor);
            if ($replaced === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That card to replace was not found.', 'replacementFor names no card of this person.', ['replacementFor' => 'No card of this person has this id.']);
            }
        }
        $digest = $this->numbers->digest($number);
        $withAssigner = $this->assignedBy->isThere();

        return $this->connections->connection()->transaction(function () use ($person, $number, $name, $replaced, $digest, $assignedBy, $withAssigner, $importLinkId, $importField): AccessCard|Refusal {
            if (! $this->locks->acquireForTransaction(self::LOCK, self::LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another access card is still being assigned.');
            }
            $assigned = AccessCard::query()->where('number_digest', $digest)->whereNull('unassigned_at')->lockForUpdate()->first();
            if ($assigned !== null && $assigned->person_id === $person->id) {
                if ($replaced !== null && $replaced->id !== $assigned->id) {
                    $this->unassignLocked($replaced);
                }

                return $assigned;
            }
            if ($assigned !== null) {
                return new Refusal(RefusalCode::AccessCardTaken, 'This card is assigned already. Unassign it first, or use another card.', 'The card is assigned already; a card is assigned to one person at a time.', ['number' => 'This card is assigned already.']);
            }
            if ($replaced !== null) {
                $this->unassignLocked($replaced);
            }
            $card = new AccessCard([
                'person_id' => $person->id,
                'name' => $name ?? self::DEFAULT_NAME,
                'number_digest' => $digest,
                'encrypted_number' => $this->numbers->encrypt($number),
                'unassigned_at' => null,
                'import_link_id' => $importLinkId,
                'import_field' => $importLinkId === null ? null : $importField,
                ...($withAssigner ? $this->keyColumns->columns($assignedBy, 'access_cards', 'assigned') : []),
            ]);
            $card->save();
            $this->hooks->announce(HookName::AccessCardAssigned, ['personId' => $person->public_id, 'accessCardId' => $card->public_id]);
            $this->log->info('Access card assigned', ['accessCardId' => $card->public_id, 'personId' => $person->public_id]);

            return $card;
        });
    }

    /**
     * Unassign a card: it stops being the person's now, and is never assigned again as this row. One
     * unassigned already is left as it is. The caller has its actor set.
     *
     * @param  AccessCard  $card  The card the path named, read before the transaction.
     * @return AccessCard The card as it now stands.
     */
    public function unassign(AccessCard $card): AccessCard
    {
        return $this->connections->connection()->transaction(fn (): AccessCard => $this->unassignLocked($card));
    }

    /**
     * One page of a person's cards, unassigned ones included, the newest first.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<AccessCard>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = AccessCard::query()->where('person_id', $person->id)->orderByDesc('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems(array_values(array_filter($found->items, static fn (mixed $card): bool => $card instanceof AccessCard)));
    }

    /**
     * The people who assigned some cards, by their row keys, in one statement however many cards are asked
     * about. Until the column is there ({@see AssignedByColumn}), nobody is recorded, and nothing is read.
     *
     * @param  list<AccessCard>  $cards  The cards.
     * @return array<int, Person> By the person's row key; a card whose assigner is not recorded names none.
     */
    public function assignersOf(array $cards): array
    {
        if (! $this->assignedBy->isThere()) {
            return [];
        }
        $keys = array_values(array_unique(array_filter(array_map(static fn (AccessCard $card): ?int => $card->assigned_by_person_id, $cards), static fn (?int $key): bool => $key !== null)));
        $people = [];
        foreach ($keys === [] ? [] : Person::query()->whereKey($keys)->get() as $person) {
            $people[$person->id] = $person;
        }

        return $people;
    }

    /**
     * The reference to the integration key that assigned a card; null where none did.
     *
     * @param  AccessCard  $card  The card.
     */
    public function assigningKeyOf(AccessCard $card): ?Reference
    {
        return $this->keys->referenceOf($card->assigned_by_integration_key_id);
    }

    /**
     * The references to the integration keys that assigned some cards, in one statement.
     *
     * @param  list<AccessCard>  $cards  The cards.
     * @return array<int, Reference> By the key's row key.
     */
    public function assigningKeysOf(array $cards): array
    {
        return $this->keys->referencesOf(array_map(static fn (AccessCard $card): ?int => $card->assigned_by_integration_key_id, $cards));
    }

    /**
     * The person who assigned a card; null where nobody is recorded.
     *
     * @param  AccessCard  $card  The card.
     */
    public function assignerOf(AccessCard $card): ?Person
    {
        $key = $card->assigned_by_person_id;

        return $key === null ? null : ($this->assignersOf([$card])[$key] ?? null);
    }

    /**
     * A person's card by its public id, unassigned or not.
     *
     * @param  Person  $person  Whose it must be.
     * @param  string  $publicId  The id as a path or a body gave it.
     * @return ?AccessCard Null where no card of that person has the id.
     */
    public function ofPerson(Person $person, string $publicId): ?AccessCard
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }

        return AccessCard::query()->where('public_id', $publicId)->where('person_id', $person->id)->first();
    }

    /**
     * The card assigned now with a number, as the samples ask so as not to assign one twice.
     *
     * @param  AccessCardNumber  $number  The number.
     */
    public function assignedOf(AccessCardNumber $number): ?AccessCard
    {
        return AccessCard::query()->where('number_digest', $this->numbers->digest($number))->whereNull('unassigned_at')->first();
    }

    /**
     * Whether a card with a number was assigned to a person and is unassigned from them now, by an
     * unassign or a replacement: what was taken away here is not given back by an import.
     *
     * @param  Person  $person  The person.
     * @param  AccessCardNumber  $number  The number.
     */
    public function wasUnassignedFrom(Person $person, AccessCardNumber $number): bool
    {
        return AccessCard::query()->where('person_id', $person->id)->where('number_digest', $this->numbers->digest($number))->whereNotNull('unassigned_at')->exists();
    }

    /**
     * The newest card an import source's record brought a person from one of its fields, assigned or not.
     *
     * @param  Person  $person  Whose it is.
     * @param  int  $importLinkId  The link of the record.
     * @param  string  $importField  The import's field its number was in.
     * @return ?AccessCard Null where the record brought them none from that field.
     */
    public function lastBroughtFrom(Person $person, int $importLinkId, string $importField): ?AccessCard
    {
        return AccessCard::query()->where('person_id', $person->id)->where('import_link_id', $importLinkId)->where('import_field', $importField)->orderByDesc('id')->first();
    }

    /**
     * Whether a person holds now, assigned here by hand and not by an import, a card of the same number
     * as another card.
     *
     * @param  Person  $person  The person.
     * @param  AccessCard  $card  The other card.
     */
    public function holdsByHand(Person $person, AccessCard $card): bool
    {
        return AccessCard::query()->where('person_id', $person->id)->where('number_digest', $card->number_digest)->whereNull('import_link_id')->whereNull('unassigned_at')->exists();
    }

    /**
     * Of some people, those with a card assigned to them now, in one statement (docs/design.md CERT-15): a card
     * unassigned or replaced is not.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int> The row keys of those with one, each once.
     */
    public function assignedAmong(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }

        return array_values(array_map('intval', AccessCard::query()->whereIn('person_id', array_values(array_unique($personKeys)))->whereNull('unassigned_at')->distinct()->pluck('person_id')->all()));
    }

    /**
     * The person a scanned text is the number of a card assigned to, at a moment: one read, by the
     * digest's index, for every text whatever its shape, joined to the person the card names now.
     *
     * @param  string  $presented  The text exactly as it was shown.
     * @param  \DateTimeImmutable  $at  The moment it was shown.
     * @return ?PublicId Null for text that is no card's, a card never assigned, and one not assigned at that moment.
     */
    public function holderAt(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?PublicId
    {
        $moment = $at->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT);
        $card = AccessCard::query()
            ->join('people', 'people.id', '=', 'access_cards.person_id')
            ->where('access_cards.number_digest', $this->numbers->digestOf($presented))
            ->where('access_cards.created_at', '<=', $moment)
            ->where(static fn (Builder $query): Builder => $query->whereNull('access_cards.unassigned_at')->orWhere('access_cards.unassigned_at', '>', $moment))
            ->orderByDesc('access_cards.id')
            ->first(['access_cards.created_at', 'access_cards.unassigned_at', 'people.public_id as holder_public_id']);
        if ($card === null || ! $card->assignedAt($at)) {
            return null;
        }
        $holder = PublicId::fromText((string) $card->getAttribute('holder_public_id'));

        return $holder instanceof PublicId ? $holder : null;
    }

    /**
     * Move a merged person's cards to the person kept, through the audit path (MEM-14): each stays as it
     * was, assigned or not, and is the kept person's; and each card the merged person assigned names the
     * person kept as its assigner.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    public function moveCards(Person $from, Person $to): void
    {
        foreach (AccessCard::query()->where('person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $card) {
            $card->person_id = $to->id;
            $card->save();
        }
        if (! $this->assignedBy->isThere()) {
            return;
        }
        foreach (AccessCard::query()->where('assigned_by_person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $card) {
            $card->assigned_by_person_id = $to->id;
            $card->save();
        }
    }

    /**
     * Unassign a card inside the caller's transaction, read again under its row's lock, and tell its
     * person. One unassigned already is left as it is and told again to nobody.
     *
     * @param  AccessCard  $card  The card.
     */
    private function unassignLocked(AccessCard $card): AccessCard
    {
        $locked = AccessCard::query()->whereKey($card->id)->lockForUpdate()->firstOrFail();
        if ($locked->unassigned_at !== null) {
            return $locked;
        }
        $locked->unassigned_at = CarbonImmutable::instance($this->clock->now())->utc();
        $locked->save();
        $person = Person::query()->whereKey($locked->person_id)->value('public_id');
        $this->hooks->announce(HookName::AccessCardUnassigned, ['personId' => (string) $person, 'accessCardId' => $locked->public_id]);
        $this->log->info('Access card unassigned', ['accessCardId' => $locked->public_id]);

        return $locked;
    }
}
