<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Imports\ImportFields;
use App\Support\Refusal;

/**
 * The writes of the account's member roll (docs/design.md MIG-42), as the vendor's API specification
 * documents an update of a contact and the making of one (section 21), and no others: nothing is deleted.
 *
 * The record is looked up first with the key that reads: by its id where the person has a link, and a
 * link to a contact the account no longer holds is refused as not found; only where there is no link, by
 * the email address through the list of contacts' filter, and a contact found so is taken for the
 * person's only where it carries their names. One found is adopted, and a second is never made; two
 * with the address are refused, and neither is chosen. A record is put in force only where its renewal
 * type is one the field map names as not renewing automatically, since the account could otherwise
 * charge for it. A record that already shows what is asked
 * is not written. Only then is the key that writes used, for the one update or the one contact made, and
 * it is used for nothing else. What is sent is what {@see RollWrite} carries and the fields the
 * specification names for the write, never anything of the organization or of this system.
 *
 * The last write and what the account answered are kept in the plugin's own store, with nothing secret in
 * them, so the plugin's page can say them.
 */
final readonly class RollWriter
{
    /** Where the plugin keeps its last write of the roll, to show on its page. */
    public const string LAST_WRITE = 'lastRollWrite';

    /** The status the account gives a member in force, as its specification names it. */
    private const string ACTIVE = 'Active';

    /**
     * @param  PluginContext  $context  Its settings: the two keys, the account, the field map; and its store.
     * @param  AccountApi  $api  The account's API.
     */
    public function __construct(
        private PluginContext $context,
        private AccountApi $api,
    ) {}

    /**
     * Make one person's record show what is asked.
     *
     * @param  RollWrite  $write  What it should show, and how it is found.
     * @return RollWritten|Refusal A refusal with code `unavailable` while a key or the map is not set, or the
     *                             account cannot be reached, is over its limit or refuses a key; `notFound`
     *                             for a record to update that the account does not hold; `invalidArgument` for
     *                             a write the account refused, two records of one address, an id or a level
     *                             that is not the account's, or a record that cannot be written as asked.
     */
    public function write(RollWrite $write): RollWritten|Refusal
    {
        $ready = $this->ready();
        if ($ready instanceof Refusal) {
            return $ready->code === RefusalCode::InvalidArgument ? $this->kept($write, $ready) : $ready;
        }
        [$writeKey, $readKey, $map, $accountId] = $ready;
        $contact = $this->find($readKey, $accountId, $write);
        if ($contact instanceof Refusal) {
            return $this->kept($write, $contact);
        }

        return $this->kept($write, match ($write->wanted) {
            SourceRollWanted::Added => $contact === null ? $this->add($writeKey, $accountId, $write) : new RollWritten((string) $contact['Id'], false),
            SourceRollWanted::InForce => $contact === null ? self::notHeld() : $this->putInForce($writeKey, $accountId, $map, $contact, (string) $write->paidThrough),
            SourceRollWanted::NotInForce => $contact === null ? self::notHeld() : $this->putNotInForce($writeKey, $accountId, $contact),
        });
    }

    /**
     * The id of the contact a write would be made to, found as {@see write()} finds it, with nothing
     * written and nothing kept.
     *
     * @param  RollWrite  $write  How it is found.
     * @return string|Refusal|null The contact's id; null where none is found; a refusal as {@see write()} gives one in finding it.
     */
    public function findMembership(RollWrite $write): string|Refusal|null
    {
        $ready = $this->ready();
        if ($ready instanceof Refusal) {
            return $ready;
        }
        [, $readKey, , $accountId] = $ready;
        $contact = $this->find($readKey, $accountId, $write);

        return is_array($contact) ? (string) $contact['Id'] : $contact;
    }

    /**
     * The two keys, the field map and the account, each checked, before anything is looked up.
     *
     * @return array{0: string, 1: string, 2: FieldMap, 3: int}|Refusal The key that writes, the key that
     *                                                                  reads, the map and the account's number; a refusal with code `unavailable` while a key or the map is not set or the account cannot be reached, and `invalidArgument` where the two keys are of two accounts.
     */
    private function ready(): array|Refusal
    {
        $this->api->begin();
        $writeKey = $this->context->settings->text('writeApiKey');
        if ($writeKey === null) {
            return new Refusal(RefusalCode::Unavailable, 'No key to write the roll is set.', 'The writeApiKey setting holds the key of a server application authorized with full access.');
        }
        $readKey = $this->context->settings->text('apiKey');
        if ($readKey === null) {
            return new Refusal(RefusalCode::Unavailable, 'No API key is set.', 'The apiKey setting holds the key that reads.');
        }
        $map = FieldMap::read($this->context->settings->text('fieldMap'));
        if (is_string($map)) {
            return new Refusal(RefusalCode::Unavailable, $map, 'Nothing is written while the fieldMap setting does not read.');
        }
        $accountId = $this->context->settings->integer('accountId') ?? $this->api->account($readKey);
        if ($accountId instanceof Refusal) {
            return $accountId;
        }
        $writesTo = $this->api->account($writeKey);
        if ($writesTo instanceof Refusal) {
            return $writesTo;
        }
        if ($writesTo !== $accountId) {
            return new Refusal(RefusalCode::InvalidArgument, 'The key to write the roll belongs to another account than the one read.', 'Both keys are of server applications authorized on the one account.');
        }

        return [$writeKey, $readKey, $map, $accountId];
    }

    /**
     * What the plugin says of its last write of the roll on its page; null before it has made one.
     */
    public function lastWrite(): ?string
    {
        $last = $this->context->store->get(self::LAST_WRITE);

        return is_string($last) ? $last : null;
    }

    /**
     * The record looked up with the key that reads: by its id first, and then by the email address.
     *
     * @param  string  $readKey  The key that reads.
     * @param  int  $accountId  The account's number.
     * @param  RollWrite  $write  How it is found.
     * @return array<array-key, mixed>|Refusal|null The contact; null where none is found.
     */
    private function find(#[\SensitiveParameter] string $readKey, int $accountId, RollWrite $write): array|Refusal|null
    {
        if ($write->byLink()) {
            if (preg_match('/^[1-9]\d{0,17}$/', (string) $write->sourcePersonId) !== 1) {
                return new Refusal(RefusalCode::InvalidArgument, 'The record linked to this person is not one of the account\'s contacts.', 'The account names a contact by a whole number.');
            }
            $contact = $this->api->contact($readKey, $accountId, (int) $write->sourcePersonId);

            // A link to a contact the account no longer holds is a person's to settle: nothing is looked up by the address in its place.
            return $contact ?? new Refusal(RefusalCode::NotFound, 'The contact this person is linked to is no longer at the account, so nothing is written for them.', 'A link that leads nowhere is settled by a person; the email address is used only where there is no link.');
        }
        $found = $this->api->contactsByEmail($readKey, $accountId, (string) $write->email);
        if ($found instanceof Refusal) {
            return $found;
        }
        if (count($found) > 1) {
            return new Refusal(RefusalCode::InvalidArgument, 'More than one contact at the account has this person\'s email address, and none is chosen.', 'The account says an email address is unique, and these contacts share one.');
        }
        $contact = $found[0] ?? null;
        if ($contact !== null && ! $write->namesMatch(is_string($contact['FirstName'] ?? null) ? $contact['FirstName'] : '', is_string($contact['LastName'] ?? null) ? $contact['LastName'] : '')) {
            return new Refusal(RefusalCode::InvalidArgument, 'A contact at the account has this person\'s email address under another name, so it is not taken for theirs.', 'A contact found by an email address is adopted only where its first and last names are the person\'s.');
        }

        return $contact;
    }

    /**
     * Put a record in force, paid through a day: its membership switched on, its status active, no invoice
     * made again, and the field the field map reads the last paid day from set to the day. Its level is
     * kept. A record that already shows all of it is not written.
     *
     * @param  string  $writeKey  The key that writes.
     * @param  int  $accountId  The account's number.
     * @param  FieldMap  $map  The field map.
     * @param  array<array-key, mixed>  $contact  The contact as the account gives it.
     * @param  string  $paidThrough  The last day paid, `Y-m-d`.
     */
    private function putInForce(#[\SensitiveParameter] string $writeKey, int $accountId, FieldMap $map, array $contact, string $paidThrough): RollWritten|Refusal
    {
        $id = (int) $contact['Id'];
        if (! is_array($contact['MembershipLevel'] ?? null)) {
            return new Refusal(RefusalCode::InvalidArgument, 'The contact holds no membership level at the account, so it is not put in force there.', 'The write in force keeps the level a contact has, and sets none.');
        }
        $field = self::paidThroughField($map, $contact);
        if ($field instanceof Refusal) {
            return $field;
        }
        $renewal = self::renewalRefusal($map, $contact);
        if ($renewal !== null) {
            return $renewal;
        }
        $membership = $map->membership($contact) ?? [];
        if (($contact['MembershipEnabled'] ?? null) === true && ($contact['Status'] ?? null) === self::ACTIVE && ($membership[ImportFields::PAID_THROUGH] ?? null) === $paidThrough) {
            return new RollWritten((string) $id, false);
        }
        // To confirm at the account (migrationPlan.md step 4.10, on a test contact): whether the API takes a
        // new renewal day in the field values; the vendor's specification says a field value may be a date
        // in ISO 8601, so the day is sent as Y-m-d.
        // To confirm: which of the contact's fields the card system at the doors follows; the import reads
        // MembershipEnabled as in force (R493), so that is what this write sets.
        // RecreateInvoice false: the specification says the account makes an invoice again unless the call
        // says not (MIG-26: a membership billed here is in force there at no charge).
        $answer = $this->api->updateContact($writeKey, $accountId, $id, [
            'Id' => $id,
            'MembershipEnabled' => true,
            'Status' => self::ACTIVE,
            'RecreateInvoice' => false,
            'FieldValues' => [['FieldName' => $field, 'Value' => $paidThrough]],
        ]);

        return self::writtenOf($answer, $id);
    }

    /**
     * Put a record not in force: its membership switched off, which the account calls suspended, and
     * nothing else changed. A record whose membership is already switched off is not written.
     *
     * @param  string  $writeKey  The key that writes.
     * @param  int  $accountId  The account's number.
     * @param  array<array-key, mixed>  $contact  The contact as the account gives it.
     */
    private function putNotInForce(#[\SensitiveParameter] string $writeKey, int $accountId, array $contact): RollWritten|Refusal
    {
        $id = (int) $contact['Id'];
        if (($contact['MembershipEnabled'] ?? null) !== true) {
            return new RollWritten((string) $id, false);
        }
        // To confirm (migrationPlan.md step 4.10): which field the card system at the doors follows. Only
        // MembershipEnabled is sent: the specification says false is a member suspended, the level is kept,
        // and the vendor's help says resuming leaves the renewal day as it was (section 21, from a summary,
        // to confirm on its pages).
        $answer = $this->api->updateContact($writeKey, $accountId, $id, ['Id' => $id, 'MembershipEnabled' => false]);

        return self::writtenOf($answer, $id);
    }

    /**
     * Make a record for a person the account has none of: their email address and two names, their
     * membership switched on at the level, and no invoice made.
     *
     * @param  string  $writeKey  The key that writes.
     * @param  int  $accountId  The account's number.
     * @param  RollWrite  $write  The person's address, names and level.
     */
    private function add(#[\SensitiveParameter] string $writeKey, int $accountId, RollWrite $write): RollWritten|Refusal
    {
        if (preg_match('/^[1-9]\d{0,17}$/', (string) $write->sourcePlanId) !== 1) {
            return new Refusal(RefusalCode::InvalidArgument, 'The level this person is added at is not one of the account\'s levels.', 'The account names a level by a whole number.');
        }
        // To confirm (migrationPlan.md step 4.10, on a test contact): whether the account sends an email to
        // a contact made through its API, and whether the level's approval then applies, which could leave
        // the contact pending. No status is sent, since the specification gives none for a new member.
        $answer = $this->api->createContact($writeKey, $accountId, [
            'Email' => (string) $write->email,
            'FirstName' => (string) $write->firstName,
            'LastName' => (string) $write->lastName,
            'MembershipEnabled' => true,
            'MembershipLevel' => ['Id' => (int) $write->sourcePlanId],
            'RecreateInvoice' => false,
        ]);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $id = $answer['Id'] ?? null;

        return is_int($id) && $id > 0 ? new RollWritten((string) $id, true) : self::refused('The account\'s answer to the making of a contact is not what its documentation gives.');
    }

    /**
     * Why a contact is not put in force for its renewal type, or null where it is a confirmed manual
     * renewal (MIG-14, MIG-16): a membership billed here is never renewed there, and moving the renewal
     * day of one that renews automatically would have the account charge the card on file on that day. The
     * value is read as the account gives it, untrimmed, and only a value the map names in `falseValues` is
     * taken for a contact that does not renew automatically: a value that is missing, empty or not plain
     * text, the automatic value, and any value the map does not name are each refused.
     *
     * @param  FieldMap  $map  The field map.
     * @param  array<array-key, mixed>  $contact  The contact as the account gives it.
     */
    private static function renewalRefusal(FieldMap $map, array $contact): ?Refusal
    {
        $source = $map->memberships[ImportFields::RENEWS_AUTOMATICALLY] ?? null;
        if ($source === null || $source->equals === null || $source->falseValues === null) {
            return new Refusal(RefusalCode::InvalidArgument, 'The field map does not name the renewal types of a contact that does not renew automatically, so no contact is put in force there: the account could charge for it.', 'The memberships renewsAutomatically entry gives equals and falseValues.');
        }
        $text = $source->plainTextIn($contact);
        if ($text === null || trim($text) === '') {
            return new Refusal(RefusalCode::InvalidArgument, 'The contact\'s renewal type is missing or empty at the account, so it is not put in force there: the account could charge for it.', 'The write in force is made only where the contact\'s renewal type is one the field map names in falseValues.');
        }
        if ($text === $source->equals) {
            return new Refusal(RefusalCode::InvalidArgument, 'The contact renews automatically at the account, so it is not put in force there: the account could charge for it.', 'The write in force is made only where the contact\'s renewal type is one the field map names in falseValues.');
        }
        if (! in_array($text, $source->falseValues, true)) {
            return new Refusal(RefusalCode::InvalidArgument, 'The contact\'s renewal type is not one the field map names as not renewing automatically, so it is not put in force there: the account could charge for it.', 'The write in force is made only where the contact\'s renewal type is one the field map names in falseValues.');
        }

        return null;
    }

    /**
     * The name of the contact's field the map reads the last paid day from, which the write sets: one of
     * its field values, read as it is.
     *
     * @param  FieldMap  $map  The field map.
     * @param  array<array-key, mixed>  $contact  The contact.
     */
    private static function paidThroughField(FieldMap $map, array $contact): string|Refusal
    {
        $source = $map->memberships[ImportFields::PAID_THROUGH] ?? null;
        $path = $source !== null && count($source->paths) === 1 && $source->equals === null && $source->values === null && $source->matches === null ? $source->paths[0] : null;
        if ($path === null || in_array($path, FieldMap::PROPERTIES, true) || str_contains($path, '.')) {
            return new Refusal(RefusalCode::InvalidArgument, 'The field map does not read the last paid day from one of the contact\'s fields as it is, so it is not written.', 'The memberships paidThrough entry names one field value of a contact.');
        }
        $fieldValues = is_array($contact['FieldValues'] ?? null) ? $contact['FieldValues'] : [];
        foreach ($fieldValues as $field) {
            if (is_array($field) && is_string($field['FieldName'] ?? null) && ($field['FieldName'] === $path || ($field['SystemCode'] ?? null) === $path)) {
                return $field['FieldName'];
            }
        }

        return new Refusal(RefusalCode::InvalidArgument, 'The contact does not carry the field the map reads the last paid day from, so it is not written.', 'A contact in force carries the field the memberships paidThrough entry names.');
    }

    /**
     * What came of an update: the record written, where the account answers the contact asked.
     *
     * @param  array<array-key, mixed>|Refusal  $answer  The account's answer.
     * @param  int  $id  The contact's id.
     */
    private static function writtenOf(array|Refusal $answer, int $id): RollWritten|Refusal
    {
        if ($answer instanceof Refusal) {
            return $answer;
        }

        return ($answer['Id'] ?? null) === $id ? new RollWritten((string) $id, true) : self::refused('The account\'s answer to the update of a contact is not what its documentation gives.');
    }

    /**
     * Keep the write and what the account answered in the plugin's own store, and hand the answer on.
     *
     * @param  RollWrite  $write  The write.
     * @param  RollWritten|Refusal  $answer  What came of it.
     */
    private function kept(RollWrite $write, RollWritten|Refusal $answer): RollWritten|Refusal
    {
        $what = match ($write->wanted) {
            SourceRollWanted::InForce => 'In force',
            SourceRollWanted::NotInForce => 'Not in force',
            SourceRollWanted::Added => 'Added',
        };
        $outcome = match (true) {
            $answer instanceof Refusal => 'refused: '.$answer->message,
            $answer->changed => "contact {$answer->sourcePersonId} written",
            default => "contact {$answer->sourcePersonId} already showed it, so nothing was written",
        };
        $this->context->store->put(self::LAST_WRITE, mb_substr("{$what}, {$outcome}", 0, 200));

        return $answer;
    }

    /**
     * The refusal of a write to a record the account does not hold.
     */
    private static function notHeld(): Refusal
    {
        return new Refusal(RefusalCode::NotFound, 'The account holds no contact for this person, so there is nothing to change.', 'The record is looked up by the link and by the email address.');
    }

    /**
     * A refusal of the account's.
     *
     * @param  string  $why  What happened, for an admin; nothing of the answer's body.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The import source\'s outside system did not answer as its documentation gives.');
    }
}
