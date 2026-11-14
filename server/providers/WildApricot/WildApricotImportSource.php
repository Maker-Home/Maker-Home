<?php

declare(strict_types=1);

namespace Providers\WildApricot;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSource;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportKind;
use App\Support\Api\StandardRefusals;
use App\Support\Imports\ImportFields;
use App\Support\Refusal;

/**
 * The mirror's source (docs/design.md MIG-2, MIG-6): the account's people and memberships, read through
 * its API ({@see AccountApi}), a page of contacts at a time, and given to the import by the import's own
 * field names through the account's field map ({@see FieldMap}).
 *
 * A person is a contact, by the contact's id. A membership is the membership a contact holds on its
 * level, by the contact's id and the level's together (`<contact>:<level>`), since the account gives a
 * membership no id of its own, with the contact as its person: a contact who changes level is then a new
 * record of a membership, and the one on the old level is a record the account no longer gives (R208).
 * A contact the map finds no plan for holds none, so a page of
 * memberships may hold fewer records than it read. The first page of a kind reads the id of every
 * contact in one call and holds no record, and each later page reads the next of them by id, in the
 * order of their ids, so no one read makes more than one paced call to the list of contacts and each
 * fits inside the limit on one provider call (INT-11); each cursor carries
 * the ids still to read, so the contacts are read as they stood when the read began, and one added or
 * removed meanwhile shifts no other: one added is read by the next run, and one removed is not answered.
 * It only reads, and keeps nothing: what a record becomes is the import's decision.
 *
 * Nothing is read while the field map is not set or cannot be read, whatever the run, since without it
 * nothing can be said of what a field holds: the refusal says so. Nor is anything read without a key,
 * nor once a contact shows that the map names a field the account does not have, which would otherwise
 * read as empty on every contact. A refresh names its people, and only those contacts are read, by id.
 */
final readonly class WildApricotImportSource implements ImportSource
{
    /** The front of every cursor it gives. */
    private const string CURSOR = 'contacts:';

    /** The most a cursor's ids may take once unpacked. */
    private const int CURSOR_MAXIMUM_BYTES = 10_000_000;

    /**
     * @param  ProviderContext  $context  Its settings: the key, the account, the field map.
     * @param  AccountApi  $api  The account's API.
     */
    public function __construct(
        private ProviderContext $context,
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
        $unknown = $map->unknownNames($fields);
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
        if ($request->kind !== ImportKind::People && $request->kind !== ImportKind::Memberships) {
            return StandardRefusals::malformed(['kind' => "This source does not read {$request->kind->value}."]);
        }
        $remaining = null;
        if ($request->cursor !== null) {
            $remaining = self::idsIn($request->cursor);
            if ($remaining === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this source gave.']);
            }
        }
        $map = FieldMap::read($this->context->settings->text('fieldMap'));
        if (is_string($map)) {
            return new Refusal(RefusalCode::Unavailable, $map, 'The provider reads nothing until its fieldMap setting is set.');
        }
        $key = $this->context->settings->text('apiKey');
        if ($key === null) {
            return new Refusal(RefusalCode::Unavailable, 'No API key is set, so nothing is read.', 'The provider reads nothing until its apiKey setting is set.');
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

            return new ImportPage([], $ids === [] ? null : self::cursorOf($ids));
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

        return new ImportPage($records, $rest === [] ? null : self::cursorOf($rest));
    }

    /**
     * The cursor of the ids still to read: packed, since it holds every one of them.
     *
     * @param  non-empty-list<int>  $ids  The ids, in the order they are read.
     */
    private static function cursorOf(array $ids): string
    {
        $packed = gzdeflate(implode(',', $ids), 9);

        return self::CURSOR.rtrim(strtr(base64_encode($packed === false ? '' : $packed), '+/', '-_'), '=');
    }

    /**
     * The ids still to read from a cursor this source gave, or null for one it did not give.
     *
     * @param  string  $cursor  The cursor.
     * @return ?list<int>
     */
    private static function idsIn(string $cursor): ?array
    {
        if (! str_starts_with($cursor, self::CURSOR)) {
            return null;
        }
        $packed = base64_decode(strtr(substr($cursor, strlen(self::CURSOR)), '-_', '+/'), true);
        $text = $packed === false || $packed === '' ? false : @gzinflate($packed, self::CURSOR_MAXIMUM_BYTES);
        if (! is_string($text) || preg_match('/^\d{1,18}(,\d{1,18})*$/', $text) !== 1) {
            return null;
        }

        return array_map(intval(...), explode(',', $text));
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
