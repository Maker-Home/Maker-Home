<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportKind;
use App\Support\Api\StandardRefusals;
use App\Support\Imports\ImportFields;
use App\Support\Refusal;

/**
 * The mirror's source (docs/design.md MIG-2, MIG-6, D179): the account's people and memberships, read
 * through its API ({@see AccountApi}), a page of contacts at a time, and its invoices and payments, one
 * document a page, each given to the import by the import's own field names through the account's field
 * map ({@see FieldMap}).
 *
 * A person is a contact, by the contact's id. A membership is the membership a contact holds on its
 * level, by the contact's id and the level's together (`<contact>:<level>`), since the account gives a
 * membership no id of its own, with the contact as its person: a contact who changes level is then a new
 * record of a membership, and the one on the old level is a record the account no longer gives (R208).
 * A contact the map finds no plan for holds none, so a page of
 * memberships may hold fewer records than it read. The first page of a kind reads the id of every
 * contact in one call and holds no record, and each later page reads the next of them by id, in the
 * order of their ids, so no one read makes more than one paced call to the list of contacts and each
 * fits inside the limit on one plugin call (INT-11); each cursor carries
 * the ids still to read, so the contacts are read as they stood when the read began, and one added or
 * removed meanwhile shifts no other: one added is read by the next run, and one removed is not answered.
 * An invoice and a payment are read by their own ids too: every id first, in one call (or those of the
 * contacts a refresh names), then many to a page from the account's list, kept to those ids, and by id
 * whatever the list did not give, a payment with what it was allocated to. A map that reads none of them
 * reads nothing of them. Where it is asked for only what changed since a moment, it answers only the
 * records the account says changed since: a contact by when its profile was last changed, an invoice or
 * a payment by when it was last changed or else made.
 * It only reads, and keeps nothing: what a record becomes is the import's decision.
 *
 * Nothing is read while the field map is not set or cannot be read, whatever the run, since without it
 * nothing can be said of what a field holds: the refusal says so. Nor is anything read without a key,
 * nor once a contact shows that the map names a field the account does not have, which would otherwise
 * read as empty on every contact. A refresh names its people, and only those contacts are read, by id.
 */
final readonly class WildApricotImportSource implements ImportSourceInterface
{
    /** The front of every cursor of contacts it gives. */
    private const string CURSOR = 'contacts:';

    /** The front of every cursor of invoices it gives. */
    private const string INVOICE_CURSOR = 'invoices:';

    /** The front of every cursor of payments it gives. */
    private const string PAYMENT_CURSOR = 'payments:';

    /** The most calls one page of invoices or payments makes for documents and for allocations. */
    private const int CALLS_PER_PAGE = 20;

    /** The most a cursor's ids may take once unpacked. */
    private const int CURSOR_MAXIMUM_BYTES = 10_000_000;

    /**
     * @param  PluginContext  $context  Its settings: the key, the account, the field map.
     * @param  AccountApi  $api  The account's API.
     */
    public function __construct(
        private PluginContext $context,
        private AccountApi $api,
    ) {}

    /**
     * Ask for a token with the key, which proves the key and names the account, and compare the field
     * map's names with the account's contact fields, so a name mistyped in the map fails here; it changes
     * nothing.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $key = $this->context->settings->text('apiKey');
        if ($key === null) {
            return new SelfTestOutcome(false, 'No API key is set.');
        }
        $account = $this->api->account($key);
        if ($account instanceof Refusal) {
            return new SelfTestOutcome(false, $account->message);
        }
        $map = FieldMap::read($this->context->settings->text('fieldMap'));
        if (is_string($map)) {
            return new SelfTestOutcome(true, "The key was taken for account {$account}. {$map}");
        }
        $fields = $this->api->contactFieldNames($key, $this->context->settings->integer('accountId'));
        if ($fields instanceof Refusal) {
            return new SelfTestOutcome(false, $fields->message);
        }
        $unknown = [...$map->unknownNames($fields), ...$map->unknownDocumentNames(null)];
        if ($unknown !== []) {
            return new SelfTestOutcome(false, "The key was taken for account {$account}, but the field map names what the account has no field for: ".implode(', ', $unknown).'. Nothing is read until the map is corrected.');
        }

        return new SelfTestOutcome(true, "The key was taken for account {$account}. The field map reads, and the account has every field it names.");
    }

    /**
     * Read one page of people or of memberships.
     *
     * @param  ImportRequest  $request  What to read.
     * @return ImportPage|Refusal A refusal with code `malformed` for a kind it does not read or a cursor it
     *                            did not give; `unavailable` while the field map or the key is not set, or
     *                            when the account does not answer as documented.
     */
    #[\Override]
    public function read(ImportRequest $request): ImportPage|Refusal
    {
        if ($request->kind === ImportKind::Invoices || $request->kind === ImportKind::Payments) {
            return $this->readDocuments($request);
        }
        if ($request->kind !== ImportKind::People && $request->kind !== ImportKind::Memberships) {
            return StandardRefusals::malformed(['kind' => "This source does not read {$request->kind->value}."]);
        }
        $remaining = null;
        if ($request->cursor !== null) {
            $remaining = self::idsIn(self::CURSOR, $request->cursor);
            if ($remaining === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this source gave.']);
            }
        }
        $map = FieldMap::read($this->context->settings->text('fieldMap'));
        if (is_string($map)) {
            return new Refusal(RefusalCode::Unavailable, $map, 'The plugin reads nothing until its fieldMap setting is set.');
        }
        $key = $this->context->settings->text('apiKey');
        if ($key === null) {
            return new Refusal(RefusalCode::Unavailable, 'No API key is set, so nothing is read.', 'The plugin reads nothing until its apiKey setting is set.');
        }
        $accountId = $this->context->settings->integer('accountId');
        if ($remaining === null && $request->onlyPeople !== null) {
            // A refresh names its people: they alone are read, by id, as the later pages read the rest.
            $wanted = array_values(array_unique(array_map(intval(...), array_filter($request->onlyPeople, static fn (string $id): bool => preg_match('/^\d{1,18}$/', $id) === 1))));
            sort($wanted);
            $remaining = $wanted;
        }
        if ($remaining === null) {
            // The ids are a read of their own, so no one read makes more than one paced call to the list of contacts.
            $ids = $this->api->contactIds($key, $accountId);
            if ($ids instanceof Refusal) {
                return $ids;
            }
            sort($ids);

            return new ImportPage([], $ids === [] ? null : self::cursorOf(self::CURSOR, $ids));
        }
        if ($remaining === []) {
            return new ImportPage([], null);
        }
        $top = min($request->limit, AccountApi::PAGE_MAXIMUM);
        $contacts = $this->api->contactsById($key, $accountId, array_slice($remaining, 0, $top));
        if ($contacts instanceof Refusal) {
            return $contacts;
        }
        $rest = array_slice($remaining, $top);

        $records = [];
        foreach ($contacts as $contact) {
            $unknown = $map->unknownNames(FieldSource::fieldNamesOf($contact));
            if ($unknown !== []) {
                // A name the contact neither has as a property nor as a field is a mistake in the map, never an empty value.
                return new Refusal(RefusalCode::Unavailable, 'The field map names what the account\'s contacts have no field for: '.implode(', ', $unknown).'. Nothing is read until the map is corrected.', 'Every name in the fieldMap setting is a documented property of a contact or one of the account\'s contact fields.');
            }
            $id = $contact['Id'] ?? null;
            if (! is_int($id) && ! (is_string($id) && $id !== '')) {
                continue;
            }
            $changedAt = self::moment($contact['ProfileLastUpdated'] ?? null);
            if ($request->changedSince !== null && $changedAt !== null && $changedAt <= $request->changedSince) {
                continue;
            }
            if ($request->kind === ImportKind::People) {
                $records[] = new ImportedRecord(ImportKind::People, (string) $id, $map->person($contact), $changedAt);

                continue;
            }
            $membership = $map->membership($contact);
            if ($membership !== null) {
                // The account gives a membership no id of its own: it is the contact's on a level, so a change of level is a new record.
                $records[] = new ImportedRecord(ImportKind::Memberships, $id.':'.$membership[ImportFields::PLAN_REFERENCE], [...$membership, ImportFields::PERSON_REFERENCE => (string) $id], $changedAt);
            }
        }

        return new ImportPage($records, $rest === [] ? null : self::cursorOf(self::CURSOR, $rest));
    }

    /**
     * Read one page of invoices or of payments. The first page reads the id of every one in one call, or
     * for a refresh those of the contacts it names, and holds no record. Each later page reads many of them
     * from the account's list, by position, keeping those whose ids the first page read; once the list
     * gives no more, what it did not give is read by id. A payment allocated to something is read with its
     * allocations, so a page makes at most {@see CALLS_PER_PAGE} calls for documents and allocations, and
     * fits inside the limit on one plugin call. Where only what changed since a moment is asked for, a
     * document the account says has not changed since is passed over, and no allocation of it is read.
     * Every page reads at least one id from the cursor, so the cursor shrinks with each page. One the
     * account no longer holds when its page comes is not answered. A map that reads none of the kind reads
     * nothing and makes no call.
     *
     * @param  ImportRequest  $request  What to read: invoices or payments.
     */
    private function readDocuments(ImportRequest $request): ImportPage|Refusal
    {
        $invoices = $request->kind === ImportKind::Invoices;
        $front = $invoices ? self::INVOICE_CURSOR : self::PAYMENT_CURSOR;
        $position = null;
        $remaining = null;
        if ($request->cursor !== null) {
            $read = self::documentCursorIn($front, $request->cursor);
            if ($read === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this source gave.']);
            }
            [$position, $remaining] = $read;
        }
        $map = FieldMap::read($this->context->settings->text('fieldMap'));
        if (is_string($map)) {
            return new Refusal(RefusalCode::Unavailable, $map, 'The plugin reads nothing until its fieldMap setting is set.');
        }
        if (! ($invoices ? $map->readsInvoices() : $map->readsPayments())) {
            return new ImportPage([], null);
        }
        $key = $this->context->settings->text('apiKey');
        if ($key === null) {
            return new Refusal(RefusalCode::Unavailable, 'No API key is set, so nothing is read.', 'The plugin reads nothing until its apiKey setting is set.');
        }
        $accountId = $this->context->settings->integer('accountId');
        $documents = $invoices ? AccountApi::INVOICES : AccountApi::PAYMENTS;
        if ($remaining === null) {
            $ids = [];
            $contacts = $request->onlyPeople === null ? [null] : array_values(array_unique(array_map(intval(...), array_filter($request->onlyPeople, static fn (string $id): bool => preg_match('/^\d{1,18}$/', $id) === 1))));
            foreach ($contacts as $contact) {
                $found = $this->api->documentIds($key, $accountId, $documents, $contact);
                if ($found instanceof Refusal) {
                    return $found;
                }
                $ids = [...$ids, ...$found];
            }
            $ids = array_values(array_unique($ids));
            sort($ids);

            // A refresh reads its few documents by id; a whole read reads them from the list, many to a call.
            return new ImportPage([], $ids === [] ? null : self::documentCursorOf($front, $request->onlyPeople === null ? 0 : null, $ids));
        }
        if ($remaining === []) {
            return new ImportPage([], null);
        }
        $wanted = array_fill_keys($remaining, true);
        $records = [];
        $calls = 0;
        if ($position !== null) {
            $top = min($request->limit, AccountApi::DOCUMENT_PAGE_MAXIMUM);
            $listed = $this->api->documentPage($key, $accountId, $documents, $position, $top);
            if ($listed instanceof Refusal) {
                return $listed;
            }
            $calls++;
            $passed = 0;
            foreach ($listed as $document) {
                $id = $document['Id'];
                if (isset($wanted[$id])) {
                    if (self::needsAllocations($invoices, $document, $request->changedSince) && $calls >= self::CALLS_PER_PAGE) {
                        break;
                    }
                    $record = $this->recordOf($request, $map, $key, $accountId, $document, $calls);
                    if ($record instanceof Refusal) {
                        return $record;
                    }
                    if ($record !== null) {
                        $records[] = $record;
                    }
                    unset($wanted[$id]);
                }
                $passed++;
            }
            // The list is read to its end once it gives fewer than were asked for; what it did not give is then read by id.
            $position = $passed === count($listed) && count($listed) < $top ? null : $position + $passed;
        } else {
            foreach (array_keys($wanted) as $id) {
                if ($calls >= self::CALLS_PER_PAGE - 1) {
                    break;
                }
                $document = $this->api->document($key, $accountId, $documents, $id);
                if ($document instanceof Refusal) {
                    return $document;
                }
                $calls++;
                unset($wanted[$id]);
                if ($document === null) {
                    continue;
                }
                $record = $this->recordOf($request, $map, $key, $accountId, $document, $calls);
                if ($record instanceof Refusal) {
                    return $record;
                }
                if ($record !== null) {
                    $records[] = $record;
                }
            }
        }
        $rest = array_keys($wanted);

        return new ImportPage($records, $rest === [] ? null : self::documentCursorOf($front, $position, $rest));
    }

    /**
     * Whether reading a document as a record calls the account again: a payment allocated to something,
     * changed since the moment asked about where one is, is read with its allocations.
     *
     * @param  bool  $invoices  Whether the document is an invoice.
     * @param  array<array-key, mixed>  $document  The document as the API gives it.
     * @param  ?\DateTimeImmutable  $changedSince  The moment only what changed since is asked for; null for everything.
     */
    private static function needsAllocations(bool $invoices, array $document, ?\DateTimeImmutable $changedSince): bool
    {
        if ($invoices || ! self::changedSince($document, $changedSince)) {
            return false;
        }
        $allocated = $document['AllocatedValue'] ?? null;

        return ! ((is_int($allocated) || is_float($allocated)) && (float) $allocated === 0.0);
    }

    /**
     * Whether a document changed since a moment, by when the account says it last changed or else was
     * made: one that says neither counts as changed.
     *
     * @param  array<array-key, mixed>  $document  The document as the API gives it.
     * @param  ?\DateTimeImmutable  $changedSince  The moment; null for any.
     */
    private static function changedSince(array $document, ?\DateTimeImmutable $changedSince): bool
    {
        $changedAt = self::moment($document['UpdatedDate'] ?? null) ?? self::moment($document['CreatedDate'] ?? null);

        return $changedSince === null || $changedAt === null || $changedAt > $changedSince;
    }

    /**
     * One document as a record of the import, read with a payment's allocations where it has any; null
     * where it has not changed since the moment asked about, or the map reads nothing of it.
     *
     * @param  ImportRequest  $request  What is read.
     * @param  FieldMap  $map  The field map.
     * @param  string  $key  The key.
     * @param  ?int  $accountId  The account's number.
     * @param  array<array-key, mixed>  $document  The document as the API gives it.
     * @param  int  $calls  The calls this page has made; one more for each allocation read.
     */
    private function recordOf(ImportRequest $request, FieldMap $map, #[\SensitiveParameter] string $key, ?int $accountId, array $document, int &$calls): ImportedRecord|Refusal|null
    {
        $invoices = $request->kind === ImportKind::Invoices;
        if (! self::changedSince($document, $request->changedSince)) {
            return null;
        }
        $unknown = $map->unknownDocumentNames($invoices ? null : FieldSource::fieldNamesOf($document));
        if ($unknown !== []) {
            $documents = $invoices ? AccountApi::INVOICES : AccountApi::PAYMENTS;

            return new Refusal(RefusalCode::Unavailable, "The field map names what the account's {$documents} have no property for: ".implode(', ', $unknown).'. Nothing is read until the map is corrected.', 'Every name in the fieldMap setting is a documented property of what its section reads.');
        }
        $id = (int) $document['Id'];
        if ($invoices) {
            $fields = $map->invoice($document);
        } else {
            $allocations = [];
            if (self::needsAllocations(false, $document, $request->changedSince)) {
                $allocations = $this->api->allocations($key, $accountId, $id);
                if ($allocations instanceof Refusal) {
                    return $allocations;
                }
                $calls++;
            }
            $fields = $map->payment($document, $allocations);
        }
        $changedAt = self::moment($document['UpdatedDate'] ?? null) ?? self::moment($document['CreatedDate'] ?? null);

        return $fields === null ? null : new ImportedRecord($request->kind, (string) $id, $fields, $changedAt);
    }

    /**
     * The cursor of the documents still to read: where in the list the next page starts, or none once
     * they are read by id, and their ids, packed.
     *
     * @param  string  $front  The front of a cursor of its kind.
     * @param  ?int  $position  How many of the list the next page passes over; null to read by id.
     * @param  non-empty-list<int>  $ids  The ids still to read.
     */
    private static function documentCursorOf(string $front, ?int $position, array $ids): string
    {
        return self::cursorOf($front.($position === null ? 'id' : 'at'.$position).':', $ids);
    }

    /**
     * Where a cursor of documents this source gave stands, or null for one it did not give.
     *
     * @param  string  $front  The front of a cursor of the kind read.
     * @param  string  $cursor  The cursor.
     * @return ?array{0: ?int, 1: list<int>} Where in the list the next page starts, or null to read by id; the ids still to read.
     */
    private static function documentCursorIn(string $front, string $cursor): ?array
    {
        if (preg_match('/^'.preg_quote($front, '/').'(id|at(\d{1,9})):/', $cursor, $match) !== 1) {
            return null;
        }
        $ids = self::idsIn($match[0], $cursor);

        return $ids === null ? null : [isset($match[2]) ? (int) $match[2] : null, $ids];
    }

    /**
     * The cursor of the ids still to read: packed, since it holds every one of them.
     *
     * @param  string  $front  The front of a cursor of its kind.
     * @param  non-empty-list<int>  $ids  The ids, in the order they are read.
     */
    private static function cursorOf(string $front, array $ids): string
    {
        $packed = gzdeflate(implode(',', $ids), 9);

        return $front.rtrim(strtr(base64_encode($packed === false ? '' : $packed), '+/', '-_'), '=');
    }

    /**
     * The ids still to read from a cursor this source gave, or null for one it did not give.
     *
     * @param  string  $front  The front of a cursor of the kind read.
     * @param  string  $cursor  The cursor.
     * @return ?list<int>
     */
    private static function idsIn(string $front, string $cursor): ?array
    {
        if (! str_starts_with($cursor, $front)) {
            return null;
        }
        $packed = base64_decode(strtr(substr($cursor, strlen($front)), '-_', '+/'), true);
        $text = $packed === false || $packed === '' ? false : @gzinflate($packed, self::CURSOR_MAXIMUM_BYTES);
        if (! is_string($text)) {
            return null;
        }
        $ids = [];
        // Each id alone, since one pattern over the ids of a whole account runs past the engine's limits.
        foreach (explode(',', $text) as $id) {
            if (preg_match('/^\d{1,18}$/', $id) !== 1) {
                return null;
            }
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * A moment as the account writes one, or null.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value as the API gives it.
     */
    private static function moment(string|int|float|bool|array|null $value): ?\DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
