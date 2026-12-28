<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRecordLinks;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\PluginActionCall;
use App\Contracts\Capabilities\PluginActions;
use App\Contracts\Capabilities\PluginCell;
use App\Contracts\Capabilities\PluginColumn;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFacts;
use App\Contracts\Capabilities\PluginForm;
use App\Contracts\Capabilities\PluginPage;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\PluginTable;
use App\Contracts\Capabilities\PluginText;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Contracts\Capabilities\SelfTestResult;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginCellType;
use App\Enums\Integrations\PluginTone;
use App\Support\Api\StandardRefusals;
use App\Support\Imports\ImportFields;
use App\Support\Money\Currencies;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The mirror's source (MIG-2, MIG-6): the account's contacts as people and memberships, its member
 * groups, membership levels, invoices, payments and events, read through its API ({@see AccountApi}) and
 * given to the import by the import's own field names through the account's field map ({@see FieldMap}).
 *
 * A person is a contact, by the contact's id. A membership is the one a contact holds on its level, by
 * the contact's id and the level's together (`<contact>:<level>`), since the account gives a membership no
 * id of its own: a contact who changes level is then a new record of a membership, and the one on the old
 * level is a record the account does not give (MIG-2); every contact that carries a level gives a record,
 * whether its membership is switched on or not, and the map's `inForce` says which. A member group is a
 * group of the account's by its id, a plan a membership level by its id, and a document or an event the
 * account's own record by its id. Every list read is counted before and after and held to both counts,
 * read again where they differ and refused after {@see READS_OF_A_LIST} reads it cannot show whole, so
 * nothing the account did not give is ever taken as gone (MIG-3); each cursor carries what is still to
 * read, so a record added or removed meanwhile shifts no other, and no page makes more than one paced
 * call to the list of contacts or {@see CALLS_PER_PAGE} calls in all, each inside the time one plugin
 * call has (INT-11). The account gives events, registrations and member groups no filter by change, so a
 * moment given for them is passed over and their lists are read whole; a document's moments and a
 * contact's profile moment are written in the account's own time with no offset and are read in its
 * zone, which the first page of a read asks for. Its reads change nothing at the account, and it keeps
 * nothing of a record, only the size of page of contacts it last settled on and the account's primary
 * domain, which the first page of a read asks for beside the zone: what a record becomes is the import's
 * decision. From that domain alone it gives the address of a record in the account's admin screens, for
 * the types whose address is known ({@see RECORD_ADDRESSES}). It also writes the account's member roll, one person's record at a time, by the
 * key kept for that alone ({@see RollWriter}, MIG-42), and the core's guard refuses every such write
 * outside production before it is asked (OPS-6). Nothing is read while the field map is not set or
 * cannot be read, without a key, where the map names a field the account does not have, which would
 * otherwise read as empty on every contact, or where it reads an admin's own note. Every read and the
 * plugin's own test are paced to the account's documented limits and, where the setting
 * `requestsPerMinute` is set, to that ceiling over every type of request.
 */
final readonly class WildApricotImportSource implements ImportRecordLinks, ImportSourceInterface, MembershipRollWriter, PluginPage, PluginStatus
{
    /** The front of every cursor of contacts it gives, once their ids are read. */
    private const string CURSOR = 'contacts:';

    /**
     * How many contacts a page reads in full to begin with: a quarter of the most the account gives, since
     * a page of the most, of about seventy fields each, ran past twelve seconds, and a quarter of it is
     * expected well inside the time one call has.
     */
    public const int PAGE_SIZE = 25;

    /** Where the plugin keeps the size of page of contacts its last read settled on, to show on its page. */
    private const string SETTLED_SIZE = 'contactPageSize';

    /** Where the plugin keeps the least size of page of contacts that answered in its last read, to show on its page. */
    private const string LEAST_SIZE = 'contactPageSizeLeast';

    /** Where the plugin keeps the account's primary domain, from which it gives a record's address in the account's admin screens. */
    public const string ACCOUNT_DOMAIN = 'accountDomain';

    /**
     * The address of a record in the account's admin screens, after its domain, by the type of a run's line,
     * the record's id in place of `%s`. Only an address observed is written (`docs/sources.md`): an invoice's,
     * by the id the API gives it. Every other type has none.
     */
    public const array RECORD_ADDRESSES = [
        'invoices' => '/admin/invoices/details/?documentId=%s',
    ];

    /**
     * The most seconds a call of a page of contacts may take, its token and its wait included, to count
     * towards a larger page: a quarter of the time one call has.
     */
    public const float QUICK_SECONDS = AccountApi::BUDGET_SECONDS / 4;

    /** How many pages in a row inside {@see QUICK_SECONDS} double the size of the next page, up to {@see PAGE_SIZE}. */
    public const int QUICK_PAGES_TO_GROW = 3;

    /** The front of the cursor of the page that reads the id of every contact, with the count to hold them to. */
    private const string COUNTED_CURSOR = 'contacts-counted:';

    /** The front of the cursor of the page that counts the contacts again, after a list of ids that did not agree. */
    private const string RECOUNT_CURSOR = 'contacts-recount:';

    /** The front of every cursor of invoices it gives. */
    private const string INVOICE_CURSOR = 'invoices:';

    /** The front of every cursor of member groups it gives. */
    private const string GROUP_CURSOR = 'groups:';

    /** Why no member group is read where the field map reads no contact's groups, for the run's list. */
    private const string GROUPS_UNREAD = 'The field map names no groups field, so no certification is brought.';

    /** The front of every cursor of payments it gives. */
    private const string PAYMENT_CURSOR = 'payments:';

    /** The front of every cursor of events read from the account's list. */
    private const string EVENT_CURSOR = 'events:';

    /** The front of every cursor of events asked for by their ids. */
    private const string EVENT_ID_CURSOR = 'events-by-id:';

    /**
     * The import's fields it reads from a fixed place with no entry of the field map, by section, with that
     * place: a membership's person is the contact it belongs to, and an invoice's day voided is its
     * `VoidedDate`.
     */
    private const array BUILT_IN = [
        'memberships' => [ImportFields::PERSON_REFERENCE => 'The contact itself'],
        'invoices' => [ImportFields::VOIDED_ON => 'VoidedDate'],
    ];

    /** The import's sections the field map covers, each with its fields in the import's order. */
    private const array MAPPED_SECTIONS = [
        'people' => ImportFields::PEOPLE,
        'memberships' => ImportFields::MEMBERSHIPS,
        'invoices' => ImportFields::INVOICES,
        'invoiceLines' => ImportFields::INVOICE_LINES,
        'payments' => ImportFields::PAYMENTS,
    ];

    /** The most calls one page of invoices, payments or events makes, besides a token. */
    public const int CALLS_PER_PAGE = 20;

    /** How many times a list is read before one that cannot be shown whole is refused. */
    public const int READS_OF_A_LIST = 3;

    /**
     * The most calls one event read in full can take: the event by its id, and its registrations counted
     * and listed as many times as a list is read. A page begins to read an event only where that many
     * calls are left to it.
     */
    public const int CALLS_PER_EVENT = 1 + 2 * self::READS_OF_A_LIST;

    /** The most a cursor's contents may take once unpacked. */
    private const int CURSOR_MAXIMUM_BYTES = 10_000_000;

    /**
     * @param  PluginContext  $context  Its settings: the key, the account, the field map.
     * @param  AccountApi  $api  The account's API.
     * @param  LoggerInterface  $log  The log, which an event not answered for its registrations is written to.
     */
    public function __construct(
        private PluginContext $context,
        private AccountApi $api,
        private LoggerInterface $log = new NullLogger,
    ) {}

    /**
     * Ask for a token with the key, which proves the key and names the account, and compare the field
     * map's names with the account's contact fields, so a name mistyped in the map fails here, as a map
     * set that does not read does, a value no catalogue of the import holds among them; it changes
     * nothing.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        $this->begin();
        $key = $this->context->settings->text('apiKey');
        if ($key === null) {
            return new SelfTestResult(false, 'No API key is set.');
        }
        $account = $this->api->account($key);
        if ($account instanceof Refusal) {
            return new SelfTestResult(false, $account->message);
        }
        $text = $this->context->settings->text('fieldMap');
        $map = FieldMap::read($text);
        if (is_string($map)) {
            // A map that is not set waits for the survey of the account's fields; one set that does not read is a fault to correct.
            return new SelfTestResult($text === null || trim($text) === '', "The key was accepted for account {$account}. {$map}");
        }
        $wrong = $this->mapAgainstFields($map, $key, $this->context->settings->integer('accountId'));
        if ($wrong !== null) {
            return new SelfTestResult(false, "The key was accepted for account {$account}, but {$wrong->message}");
        }
        $unknown = $map->unknownDocumentNames();
        if ($unknown !== []) {
            return new SelfTestResult(false, "The key was accepted for account {$account}, but the field map names what the account's invoices and payments have no property for: ".implode(', ', $unknown).'. Nothing is read until the map is corrected.');
        }

        return new SelfTestResult(true, "The key was accepted for account {$account}. The field map reads, and the account has every field it names.");
    }

    /**
     * What it can say of itself from its settings and its own store, with no call to the account: which
     * account it reads, whether its key is saved, which is read-only only as it was made at the account,
     * whether its key to write the member roll is saved, and its last write of the roll,
     * whether its field map is set, without which it reads nothing, and how many contacts a page read in
     * full in the last read, which is fewer than it begins with where the account was slow, and the least it
     * went down to in the same read of the contacts where that was fewer.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(): array
    {
        $accountId = $this->context->settings->integer('accountId');
        $keySaved = $this->context->settings->text('apiKey') !== null;
        $map = $this->context->settings->text('fieldMap');
        $settled = $this->context->store->get(self::SETTLED_SIZE);
        $least = $this->context->store->get(self::LEAST_SIZE);

        return [
            new PluginFact('Account', $accountId === null ? 'The one its key belongs to' : "Number {$accountId}"),
            $keySaved
                ? new PluginFact('Key', 'Saved. It changes nothing at the account when it was created with the read-only access setting.')
                : new PluginFact('Key', 'Not saved yet', null, PluginTone::Warning),
            $this->context->settings->text('writeApiKey') !== null
                ? new PluginFact('Key to write the member roll', 'Saved. It is used only to write the member roll, on a production site.')
                : new PluginFact('Key to write the member roll', 'Not saved, so the member roll is not written'),
            $map === null || trim($map) === ''
                ? new PluginFact('Field map', 'Not set yet, so nothing is read', null, PluginTone::Warning)
                : new PluginFact('Field map', 'Set'),
            match (true) {
                ! is_int($settled) => new PluginFact('Contacts read at a time', self::PAGE_SIZE.' to begin with, since none have been read yet'),
                is_int($least) && $least < $settled => new PluginFact('Contacts read at a time', "{$settled} in the last read; reduced to {$least} earlier in the read because the account responded slowly", null, PluginTone::Warning),
                $settled === self::PAGE_SIZE => new PluginFact('Contacts read at a time', "{$settled} in the last read"),
                default => new PluginFact('Contacts read at a time', "{$settled} in the last read, since the account was slow to answer more at once", null, PluginTone::Warning),
            },
            new PluginFact('Last write to the member roll', (new RollWriter($this->context, $this->api))->lastWrite() ?? 'None yet'),
        ];
    }

    /**
     * The one problem it meets with its settings, with no call to the account: a field map that reads and
     * names no groups field, so no member group is read and no certification is brought.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        $map = FieldMap::read($this->context->settings->text('fieldMap'));

        return $map instanceof FieldMap && ! $map->readsGroups()
            ? [new PluginProblem('Certifications can\'t be brought', 'The field map names no groups field, so no member group is read and no certification is brought. Add the groups field to the field map\'s people.')]
            : [];
    }

    /**
     * Its page, after the core's facts, from its settings alone, with no call to the account: the field map
     * as a table.
     *
     * @return list<PluginText|PluginTable|PluginForm|PluginActions|PluginFacts>
     */
    #[\Override]
    public function sections(): array
    {
        return [$this->describeFieldMap()];
    }

    /**
     * Its page offers no action, so every one is refused.
     *
     * @param  PluginActionCall  $call  The press.
     * @return Refusal A refusal with code `actionRefused`.
     */
    #[\Override]
    public function invoke(PluginActionCall $call): Refusal
    {
        return new Refusal(RefusalCode::ActionRefused, 'This plugin offers no such action.', 'The Wild Apricot plugin offers no action on its page.');
    }

    /**
     * The table of the field map: one row for each field of the import's sections the map covers, in the
     * import's order, with its section, the field, whether a map of that section is refused without it, and
     * whether the map gives it, where from and how. Its status is Mapped where the map has an entry for it,
     * Built in where the plugin reads it from a fixed place, No source, with why, where the account has none,
     * and Not mapped otherwise, as every other field is while the map is not set or does not read.
     * `signatures` is a row an agreement the map gives, or one row where it gives none.
     */
    private function describeFieldMap(): PluginTable
    {
        $map = FieldMap::read($this->context->settings->text('fieldMap'));
        $mapped = [];
        foreach ($map instanceof FieldMap ? $map->entries() : [] as [$section, $field, $source]) {
            $mapped[$section][$field] = $source;
        }
        $rows = [];
        foreach (self::MAPPED_SECTIONS as $section => $fields) {
            foreach ($fields as $field) {
                $required = in_array($field, FieldMap::REQUIRED[$section], true);
                if ($field !== ImportFields::SIGNATURES) {
                    $rows[] = self::describeField($section, $field, $required, $mapped[$section][$field] ?? null);

                    continue;
                }
                $signatures = array_filter($mapped[$section] ?? [], static fn (string $name): bool => str_starts_with($name, ImportFields::SIGNATURES.'.'), ARRAY_FILTER_USE_KEY);
                foreach ($signatures === [] ? [$field => null] : $signatures as $name => $source) {
                    $rows[] = self::describeField($section, (string) $name, $required, $source);
                }
            }
        }

        return new PluginTable('fieldMap', [
            new PluginColumn('section', 'Section', PluginCellType::Text),
            new PluginColumn('field', 'Field', PluginCellType::Text),
            new PluginColumn('required', 'Required', PluginCellType::Boolean),
            new PluginColumn('status', 'Status', PluginCellType::Status),
            new PluginColumn('readsFrom', 'Reads from', PluginCellType::Text),
            new PluginColumn('how', 'How', PluginCellType::Text),
        ], $rows, title: 'Field map');
    }

    /**
     * One row of the table of the field map.
     *
     * @param  string  $section  The section's word.
     * @param  string  $field  The import's field, as the row names it.
     * @param  bool  $required  Whether a map of the section is refused without it.
     * @param  ?FieldSource  $source  The map's entry for it; null where the map gives none.
     */
    private static function describeField(string $section, string $field, bool $required, ?FieldSource $source): PluginRow
    {
        $builtIn = self::BUILT_IN[$section][$field] ?? null;
        $none = FieldMap::NO_SOURCE[$section][$field] ?? null;
        [$status, $readsFrom, $how] = match (true) {
            $source !== null => [PluginCell::status('Mapped', PluginTone::Good), implode(', ', $source->paths), self::describeSource($source)],
            $builtIn !== null => [PluginCell::status('Built in'), $builtIn, 'As it is'],
            $none !== null => [PluginCell::status('No source'), '', $none],
            default => [PluginCell::status('Not mapped'), '', ''],
        };

        return new PluginRow(array_filter([
            'section' => self::textOf($section),
            'field' => self::textOf($field),
            'required' => PluginCell::boolean($required),
            'status' => $status,
            'readsFrom' => self::textOf($readsFrom),
            'how' => self::textOf($how),
        ], static fn (?PluginCell $cell): bool => $cell !== null));
    }

    /**
     * A cell of words, cut to the most a cell holds with "…" where they were longer; null for words that
     * are empty, which a cell never is and which is drawn as a dash.
     *
     * @param  string  $text  The words.
     */
    private static function textOf(string $text): ?PluginCell
    {
        if (trim($text) === '') {
            return null;
        }

        return PluginCell::text(mb_strlen($text) > PluginCell::TEXT_MAX_LENGTH ? mb_substr($text, 0, PluginCell::TEXT_MAX_LENGTH - 1).'…' : $text);
    }

    /**
     * How an entry of the field map makes the import's value of what it reads, in plain words.
     *
     * @param  FieldSource  $source  The entry.
     */
    private static function describeSource(FieldSource $source): string
    {
        $quoted = static fn (string $text): string => '"'.$text.'"';
        if ($source->equals !== null) {
            $no = $source->falseValues === null || $source->falseValues === [] ? '' : '; no where it is '.self::joinWithOr(array_map($quoted, $source->falseValues));

            return 'Yes where it is '.$quoted($source->equals).$no;
        }
        if ($source->matches !== null) {
            return 'Only where the whole of it has the shape '.$source->matches;
        }
        if ($source->values !== null) {
            return implode(', ', array_map(static fn (string $theirs, string $ours): string => "{$theirs}: {$ours}", array_map(strval(...), array_keys($source->values)), array_values($source->values)));
        }

        return count($source->paths) === 1 ? 'As it is' : 'As they are';
    }

    /**
     * Words joined by commas, the last two by "or".
     *
     * @param  list<string>  $words  The words, at least one.
     */
    private static function joinWithOr(array $words): string
    {
        $last = array_pop($words);

        return $words === [] ? (string) $last : implode(', ', $words).' or '.$last;
    }

    /**
     * Make one person's record at the account show what is asked, as {@see RollWriter} says.
     *
     * @param  RollWrite  $write  What it should show, and how it is found.
     */
    #[\Override]
    public function writeMembership(RollWrite $write): RollWritten|Refusal
    {
        return (new RollWriter($this->context, $this->api))->write($write);
    }

    /**
     * The id of the contact a write of the roll would be made to, found as the write finds it, with nothing written.
     *
     * @param  RollWrite  $write  The write.
     */
    #[\Override]
    public function findMembership(RollWrite $write): string|Refusal|null
    {
        return (new RollWriter($this->context, $this->api))->findMembership($write);
    }

    /**
     * Fetch one page of people, memberships, member groups, membership levels, invoices, payments or events.
     *
     * @param  ImportRequest  $request  What to read.
     * @return ImportPage|Refusal A refusal with code `invalidArgument` for a type it does not read or a cursor it
     *                            did not give; `unavailable`
     *                            while the field map or the key is not set, when the map names what the
     *                            account has no field for, when the account does not answer as documented,
     *                            or when a list cannot be shown whole.
     */
    #[\Override]
    public function fetch(ImportRequest $request): ImportPage|Refusal
    {
        $this->begin();
        if ($request->type === ImportType::Invoices || $request->type === ImportType::Payments) {
            return $this->readDocuments($request);
        }
        if ($request->type === ImportType::Groups) {
            return $this->readGroups($request);
        }
        if ($request->type === ImportType::Plans) {
            return $this->readPlans($request);
        }
        if ($request->type === ImportType::Events) {
            return $this->readEvents($request);
        }
        if ($request->type !== ImportType::People && $request->type !== ImportType::Memberships) {
            return StandardRefusals::invalidArgument(['type' => "This source does not read {$request->type->value}."]);
        }

        return $this->readContacts($request);
    }

    /**
     * Begin one call to the account: its budget, and the pace its setting `requestsPerMinute` sets over every
     * type of request, where it is set.
     */
    private function begin(): void
    {
        $this->api->begin();
        $this->api->paceTo($this->context->settings->integer('requestsPerMinute'));
    }

    /**
     * Read one page of people or of memberships. Contacts are read whole in every read but one given a
     * moment (MIG-6), which keeps to the contacts whose profile last changed on or after the moment's day
     * in the account's own time, by the account's filter on `'Profile last updated'`, the count and the
     * list of ids alike, every page of the read carrying the one day; a renewal was seen not to move that
     * moment on the account. The first page checks the map's names once against the account's list of
     * contact fields and counts the contacts; the next reads the id of every contact and holds them to
     * that count, asking again where the two differ; each later page reads the next of them by id, in the
     * order of their ids, {@see PAGE_SIZE} at a time to begin with. A page the account does not answer in
     * time is asked for again at half its size, in the next call, down to one contact, and the read goes
     * on at the size that answered; after {@see QUICK_PAGES_TO_GROW} pages in a row that each answered
     * inside {@see QUICK_SECONDS}, a quarter of the call's time, the size doubles, up to the size it began
     * with, since a page twice the size of one that took a quarter is expected inside half, so a slow
     * minute does not leave the rest of the read at one contact a call. Each cursor carries the least size
     * a page answered at, and at the end of the read the plugin keeps the size of the last page and that
     * least, to show on its page, writing each only where it differs from the one kept. One contact that
     * still does not answer gives the read up, with the sizes tried. A refresh names its people, and only
     * those contacts are read, by id.
     *
     * @param  ImportRequest  $request  What to read: people or memberships.
     */
    private function readContacts(ImportRequest $request): ImportPage|Refusal
    {
        $remaining = null;
        $counted = null;
        $recount = null;
        $day = null;
        $size = self::PAGE_SIZE;
        $tried = [];
        $quick = 0;
        $least = null;
        if ($request->cursor !== null) {
            $counted = self::countedIn(self::COUNTED_CURSOR, $request->cursor);
            $recount = self::countedIn(self::RECOUNT_CURSOR, $request->cursor);
            $paged = $counted === null && $recount === null ? self::pagedIn($request->cursor) : null;
            if ($paged !== null) {
                [$size, $tried, $remaining, $quick, $least] = $paged;
            }
            if ($counted === null && $recount === null && $remaining === null) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this source gave.']);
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
        if ($request->cursor === null) {
            // The map's names are checked once, at the first page, against the account's own list of fields.
            $wrong = $this->mapAgainstFields($map, $key, $accountId);
            if ($wrong !== null) {
                return $wrong;
            }
            if ($request->onlyPeople !== null) {
                // A refresh names its people: they alone are read, by id, as the later pages read the rest.
                $wanted = array_values(array_unique(array_map(intval(...), array_filter($request->onlyPeople, static fn (string $id): bool => preg_match('/^\d{1,18}$/', $id) === 1))));
                sort($wanted);
                $remaining = $wanted;
            } else {
                if ($request->changedSince !== null) {
                    // The account filters its contacts by the day their profile last changed, in its own time.
                    $offset = $this->api->utcOffsetMinutes($key, $accountId);
                    if ($offset instanceof Refusal) {
                        return $offset;
                    }
                    $this->keepDomain($key, $accountId);
                    $day = $request->changedSince->setTimezone(self::zoneOf($offset))->format('Y-m-d');
                }
                $count = $this->api->contactCount($key, $accountId, $day);
                if ($count instanceof Refusal) {
                    return $count;
                }

                return new ImportPage([], self::COUNTED_CURSOR.$count.':1'.($day === null ? '' : ':'.$day));
            }
        }
        if ($recount !== null) {
            $count = $this->api->contactCount($key, $accountId, $recount[2]);

            return $count instanceof Refusal ? $count : new ImportPage([], self::COUNTED_CURSOR.$count.':'.$recount[1].($recount[2] === null ? '' : ':'.$recount[2]));
        }
        if ($counted !== null) {
            return $this->contactIdsHeldTo($key, $accountId, $counted[0], $counted[1], $counted[2]);
        }
        if ($remaining === null || $remaining === []) {
            return new ImportPage([], null);
        }
        $top = max(1, min($request->limit, $size));
        $asked = array_slice($remaining, 0, $top);
        try {
            $contacts = $this->api->contactsById($key, $accountId, $asked);
        } catch (PluginTimedOut) {
            $tried[] = count($asked);
            if (count($asked) === 1) {
                // The read settled on no size; the least a page of it answered at is kept where one did.
                if ($least !== null) {
                    $this->keep(self::LEAST_SIZE, $least);
                }

                return self::givenUp($tried);
            }

            // The same contacts are asked for again in the next call, at half as many as were asked.
            return new ImportPage([], self::cursorOf(self::CURSOR, $remaining, intdiv(count($asked), 2), $tried, 0, $least));
        }
        if ($contacts instanceof Refusal) {
            return $contacts;
        }
        $least = $least === null ? $top : min($least, $top);
        $rest = array_slice($remaining, $top);
        if ($rest === []) {
            // The last page of the read: the store is written once, and only where this read found another size than the last.
            $this->keep(self::SETTLED_SIZE, $top);
            $this->keep(self::LEAST_SIZE, $least);
        }
        // A page smaller than it began with that answered quickly counts towards a larger one; a slow one starts the count again.
        $quick = $top < self::PAGE_SIZE && $this->api->secondsTaken() < self::QUICK_SECONDS ? $quick + 1 : 0;
        $next = $top;
        if ($quick >= self::QUICK_PAGES_TO_GROW) {
            $next = min(self::PAGE_SIZE, $top * 2);
            $quick = 0;
        }

        $records = [];
        foreach ($contacts as $contact) {
            $id = $contact['Id'] ?? null;
            if (! is_int($id) && ! (is_string($id) && $id !== '')) {
                continue;
            }
            if ($request->type === ImportType::People) {
                $records[] = new ImportedRecord(ImportType::People, (string) $id, $map->person($contact), self::moment($contact['ProfileLastUpdated'] ?? null, null));

                continue;
            }
            $membership = $map->membership($contact);
            if ($membership !== null) {
                // The account gives a membership no id of its own: it is the contact's on a level, so a change of level is a new record.
                // No moment is given: the profile's last change says nothing of a membership, since a renewal does not move it.
                $records[] = new ImportedRecord(ImportType::Memberships, $id.':'.$membership[ImportFields::PLAN_REFERENCE], [...$membership, ImportFields::PERSON_REFERENCE => (string) $id]);
            }
        }

        return new ImportPage($records, $rest === [] ? null : self::cursorOf(self::CURSOR, $rest, $next, [], $quick, $least));
    }

    /**
     * Keep a value in the store, writing it only where it differs from the value kept, so that a read that
     * finds what the last one did writes nothing.
     *
     * @param  string  $key  {@see SETTLED_SIZE}, {@see LEAST_SIZE} or {@see ACCOUNT_DOMAIN}.
     * @param  int|string  $value  The value this read found.
     */
    private function keep(string $key, int|string $value): void
    {
        if ($this->context->store->get($key) !== $value) {
            $this->context->store->put($key, $value);
        }
    }

    /**
     * Read the account's primary domain, from the account record the zone was read from, with no request of its
     * own, and keep it where it differs from the one kept. A domain the account
     * does not give leaves the one kept as it is and stops nothing of the read, since only a record's address
     * hangs on it.
     *
     * @param  string  $key  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     */
    private function keepDomain(#[\SensitiveParameter] string $key, ?int $accountId): void
    {
        $domain = $this->api->primaryDomainName($key, $accountId);
        if (is_string($domain)) {
            $this->keep(self::ACCOUNT_DOMAIN, $domain);
        }
    }

    /**
     * The address of a record in the account's admin screens, from the domain the plugin keeps, with no call
     * to the account: for a type of {@see RECORD_ADDRESSES} and an id of digits alone; null for every other
     * type and id, and while no domain is kept.
     *
     * @param  string  $type  The line's type.
     * @param  string  $externalId  The account's id for the record.
     */
    #[\Override]
    public function recordUrl(string $type, string $externalId): ?string
    {
        $address = self::RECORD_ADDRESSES[$type] ?? null;
        $domain = $this->context->store->get(self::ACCOUNT_DOMAIN);
        if ($address === null || ! is_string($domain) || $domain === '' || preg_match('/^\d{1,18}$/', $externalId) !== 1) {
            return null;
        }

        return 'https://'.$domain.sprintf($address, $externalId);
    }

    /**
     * Read one page of the account's member groups, each by its id with its name and its description: the
     * first page reads their list in one call, and each cursor carries the groups still to give, so the list
     * is read once in a read and a group added meanwhile shifts none. Where the map reads no contact's
     * groups, no group is read, since none would be of use, and the page says so, so the run lists it.
     *
     * @param  ImportRequest  $request  What to read: member groups.
     */
    private function readGroups(ImportRequest $request): ImportPage|Refusal
    {
        $rest = null;
        if ($request->cursor !== null) {
            $rest = self::groupsIn($request->cursor);
            if ($rest === null) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this source gave.']);
            }
        }
        $map = FieldMap::read($this->context->settings->text('fieldMap'));
        if (is_string($map)) {
            return new Refusal(RefusalCode::Unavailable, $map, 'The plugin reads nothing until its fieldMap setting is set.');
        }
        if (! $map->readsGroups()) {
            return new ImportPage([], null, self::GROUPS_UNREAD);
        }
        $key = $this->context->settings->text('apiKey');
        if ($key === null) {
            return new Refusal(RefusalCode::Unavailable, 'No API key is set, so nothing is read.', 'The plugin reads nothing until its apiKey setting is set.');
        }
        if ($rest === null) {
            $groups = $this->api->memberGroups($key, $this->context->settings->integer('accountId'));
            if ($groups instanceof Refusal) {
                return $groups;
            }
            $rest = array_map(static fn (array $group): array => [$group['id'], $group['name'], $group['description']], $groups);
        }
        $page = array_slice($rest, 0, $request->limit);
        $left = array_slice($rest, $request->limit);
        $records = array_map(static fn (array $group): ImportedRecord => new ImportedRecord(ImportType::Groups, (string) $group[0], [ImportFields::NAME => $group[1], ImportFields::DESCRIPTION => $group[2] === '' ? null : $group[2]]), $page);

        return new ImportPage($records, $left === [] ? null : self::GROUP_CURSOR.base64_encode(json_encode($left, JSON_THROW_ON_ERROR)));
    }

    /**
     * The groups still to give that a cursor of member groups carries, each its id, its name and its
     * description; null for a cursor this source did not give.
     *
     * @param  string  $cursor  The cursor.
     * @return ?list<array{0: int, 1: string, 2: string}>
     */
    private static function groupsIn(string $cursor): ?array
    {
        if (! str_starts_with($cursor, self::GROUP_CURSOR) || strlen($cursor) > self::CURSOR_MAXIMUM_BYTES) {
            return null;
        }
        $text = base64_decode(substr($cursor, strlen(self::GROUP_CURSOR)), true);
        $groups = is_string($text) ? json_decode($text, true, 3) : null;
        if (! is_array($groups) || $groups === [] || ! array_is_list($groups)) {
            return null;
        }
        $found = [];
        foreach ($groups as $group) {
            if (! is_array($group) || count($group) !== 3 || ! is_int($group[0] ?? null) || ! is_string($group[1] ?? null) || ! is_string($group[2] ?? null)) {
                return null;
            }
            $found[] = [$group[0], $group[1], $group[2]];
        }

        return $found;
    }

    /**
     * Read the account's membership levels, every one on one page, as the import's plans: the list of levels
     * read whole and held to its count, and the account's currency, in which each fee is read in minor units
     * ({@see planOf()}). Nothing is read while the field map or the key is not set, as for every type.
     *
     * @param  ImportRequest  $request  What to read: plans.
     */
    private function readPlans(ImportRequest $request): ImportPage|Refusal
    {
        if ($request->cursor !== null) {
            return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this source gave.']);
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
        $currency = $this->api->currencyCode($key, $accountId);
        if ($currency instanceof Refusal) {
            return $currency;
        }
        $levels = $this->api->membershipLevels($key, $accountId);
        if ($levels instanceof Refusal) {
            return $levels;
        }
        $records = [];
        foreach ($levels as $level) {
            $record = self::planOf($level, $currency);
            if ($record !== null) {
                $records[] = $record;
            }
        }

        return new ImportPage($records, null);
    }

    /**
     * A membership level as the import's plan, by the level's id: its name and description; its fee, which
     * is for one renewal period, in minor units of the account's currency, not given where the level has
     * none; its period, `monthly` for a monthly one, `yearly` for one of every N years whose count of years,
     * read from `YearsCount` on the period or on the level as the vendor's sample of a level writes it, is
     * one or not given, with the term then marked as assumed where none is given, `everyNYears` for another
     * count, and the period's own word, in lowerCamelCase, for any other; whether it renews from the day
     * joined; one person for an individual level and the bundle's limit, or none, for a bundle; and whether
     * an admin approves an application. A level with no id or no name is passed over.
     *
     * @param  array<array-key, mixed>  $level  The level, as the account gives it.
     * @param  string  $currency  The account's currency.
     */
    public static function planOf(array $level, string $currency): ?ImportedRecord
    {
        $id = $level['Id'] ?? null;
        $name = $level['Name'] ?? null;
        if (! is_int($id) || ! is_string($name) || trim($name) === '') {
            return null;
        }
        $period = is_array($level['RenewalPeriod'] ?? null) ? $level['RenewalPeriod'] : [];
        $periodType = is_string($period['Kind'] ?? null) ? $period['Kind'] : '';
        $years = $period['YearsCount'] ?? $level['YearsCount'] ?? null;
        $term = match (true) {
            $periodType === 'Monthly' => ImportFields::TERM_MONTHLY,
            $periodType === 'EveryNYears' && ($years === null || $years === 1) => ImportFields::TERM_YEARLY,
            $periodType === 'EveryNYears' => 'everyNYears',
            default => lcfirst($periodType),
        };
        $fee = $level['MembershipFee'] ?? null;
        $decimals = Currencies::decimals($currency);
        $review = is_array($period['ApplicationReview'] ?? null) ? $period['ApplicationReview'] : [];
        $type = $level['Type'] ?? null;
        $limit = $level['BundleMembersLimit'] ?? null;
        $description = $level['Description'] ?? null;

        return new ImportedRecord(ImportType::Plans, (string) $id, [
            ImportFields::NAME => $name,
            ImportFields::DESCRIPTION => is_string($description) && trim($description) !== '' ? $description : null,
            ImportFields::PLAN_PRICE => is_int($fee) || is_float($fee) ? (int) round($fee * (10 ** $decimals)) : null,
            ImportFields::CURRENCY => $currency,
            ImportFields::PLAN_TERM => $term,
            ImportFields::PLAN_TERM_ASSUMED => $periodType === 'EveryNYears' && $years === null,
            ImportFields::PLAN_RENEWS_FROM_JOIN => ($period['StartFromJoinDate'] ?? true) !== false,
            ImportFields::PEOPLE_COVERED => $type === 'Bundle' ? (is_int($limit) && $limit > 0 ? $limit : null) : 1,
            ImportFields::NEEDS_APPROVAL => ($review['AdminApprovalRequired'] ?? false) === true,
        ]);
    }

    /**
     * The page that reads the id of every contact, held to the count the page before read: the cursor of
     * the ids where the two agree; where they differ, the cursor of a page that counts again, until the
     * list has been read {@see READS_OF_A_LIST} times; and then a refusal, since a list of ids taken short
     * would make every contact it left out read as gone.
     *
     * @param  string  $key  The key.
     * @param  ?int  $accountId  The account's number.
     * @param  int  $count  How many contacts the account counted.
     * @param  int  $reads  How many times the list has been read, this one included.
     * @param  ?string  $day  The day the contacts' profile last changed on or after, as the count was filtered; null for every contact.
     */
    private function contactIdsHeldTo(#[\SensitiveParameter] string $key, ?int $accountId, int $count, int $reads, ?string $day): ImportPage|Refusal
    {
        $ids = $this->api->contactIds($key, $accountId, $day);
        if ($ids instanceof Refusal) {
            return $ids;
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) !== $count) {
            if ($reads >= self::READS_OF_A_LIST) {
                return self::notWhole('contacts', count($ids), $count);
            }

            return new ImportPage([], self::RECOUNT_CURSOR.'0:'.($reads + 1).($day === null ? '' : ':'.$day));
        }
        sort($ids);

        return new ImportPage([], $ids === [] ? null : self::cursorOf(self::CURSOR, $ids, self::PAGE_SIZE, [], 0, null));
    }

    /**
     * Where the map's names stand against the account's own list of contact fields: a refusal for a name
     * that is neither a documented property of a contact nor one of the account's fields, or for an admin's
     * own note read by its system code, or for an entry that reads the field an access card's number is in
     * by another name for it; null where the map reads. A field the account has and a contact
     * does not carry is then not given on that contact.
     *
     * @param  FieldMap  $map  The map.
     * @param  string  $key  The key.
     * @param  ?int  $accountId  The account's number.
     */
    private function mapAgainstFields(FieldMap $map, #[\SensitiveParameter] string $key, ?int $accountId): ?Refusal
    {
        $fields = $this->api->contactFields($key, $accountId);
        if ($fields instanceof Refusal) {
            return $fields;
        }
        $unknown = $map->unknownNames(array_map(strval(...), array_keys($fields)));
        if ($unknown !== []) {
            return new Refusal(RefusalCode::Unavailable, 'The field map names what the account\'s contacts have no field for: '.implode(', ', $unknown).'. Nothing is read until the map is corrected.', 'Every name in the fieldMap setting is a documented property of a contact or one of the account\'s contact fields.');
        }
        $notes = $map->adminNotesRead($fields);
        if ($notes !== []) {
            return new Refusal(RefusalCode::Unavailable, 'The field map reads '.implode(', ', $notes).', which is an admin\'s own note at the account and is never shown to the person it is about, so it is never read.', 'The fieldMap setting reads no admin\'s note.');
        }
        $cards = $map->accessCardFieldsReadElsewhere($fields);
        if ($cards !== []) {
            return new Refusal(RefusalCode::Unavailable, 'The field map reads the field an access card\'s number is in for '.implode(', ', $cards).', naming it another way. Nothing is read from that field but the card, so nothing is read until the map is corrected.', 'The fieldMap setting reads a card\'s field for the card alone, by its name or its system code.');
        }

        return null;
    }

    /**
     * Read one page of invoices or of payments: from the account's paged lists, newest first, voided
     * invoices asked for, to their end, and never from a list of ids, which the account does not give
     * whole. The first page asks the account's time zone; each list, of every contact or of one, is
     * counted, read from its start to its end and counted again. Given a moment, every list keeps to the
     * documents made on or after its day in the account's own time, by the lists' `StartDate`, since the
     * account gives no filter on the moment a document last changed; a refresh's lists of named people are
     * read whole, by contact. An outline gives each document as its list shows it, its payer, days,
     * amounts, the day it was voided and the moment it last changed, with no lines and nothing of what a
     * payment pays, at no call for each; a full read gives an invoice that is not voided as read by its
     * id, for its lines, and a payment allocated to something with its allocations. The moment a document
     * last changed is the account's last change of it, or the moment it was made where it never changed.
     * A page stops where its next call would pass {@see CALLS_PER_PAGE}, the count and the time zone
     * included, or where it holds as many records as were asked for, and the next page lists again from
     * the first document it did not give. A document the account does not hold when it is read by its id
     * is not answered, and a map that reads none of a type reads nothing of it.
     *
     * @param  ImportRequest  $request  What to read: invoices or payments.
     */
    private function readDocuments(ImportRequest $request): ImportPage|Refusal
    {
        $invoices = $request->type === ImportType::Invoices;
        $front = $invoices ? self::INVOICE_CURSOR : self::PAYMENT_CURSOR;
        $read = null;
        if ($request->cursor !== null) {
            $read = DocumentRead::fromCursor($front, $request->cursor, self::CURSOR_MAXIMUM_BYTES);
            if ($read === null) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this source gave.']);
            }
        }
        $map = FieldMap::read($this->context->settings->text('fieldMap'));
        if (is_string($map)) {
            return new Refusal(RefusalCode::Unavailable, $map, 'The plugin reads nothing until its fieldMap setting is set.');
        }
        if (! ($invoices ? $map->readsInvoices() : $map->readsPayments())) {
            return new ImportPage([], null);
        }
        $unknown = $map->unknownDocumentNames();
        if ($unknown !== []) {
            $documents = $invoices ? AccountApi::INVOICES : AccountApi::PAYMENTS;

            return new Refusal(RefusalCode::Unavailable, "The field map names what the account's {$documents} have no property for: ".implode(', ', $unknown).'. Nothing is read until the map is corrected.', 'Every name in the fieldMap setting is a property the account gives on what its section reads.');
        }
        $key = $this->context->settings->text('apiKey');
        if ($key === null) {
            return new Refusal(RefusalCode::Unavailable, 'No API key is set, so nothing is read.', 'The plugin reads nothing until its apiKey setting is set.');
        }
        $accountId = $this->context->settings->integer('accountId');
        $documents = $invoices ? AccountApi::INVOICES : AccountApi::PAYMENTS;
        $calls = 0;
        if ($read === null) {
            $scopes = [null];
            if ($request->onlyPeople !== null) {
                $scopes = array_values(array_unique(array_map(intval(...), array_filter($request->onlyPeople, static fn (string $id): bool => preg_match('/^\d{1,18}$/', $id) === 1))));
                sort($scopes);
                if ($scopes === []) {
                    return new ImportPage([], null);
                }
            }
            $offset = $this->api->utcOffsetMinutes($key, $accountId);
            if ($offset instanceof Refusal) {
                return $offset;
            }
            $this->keepDomain($key, $accountId);
            $calls++;
            // A refresh names its people and reads their documents whole; otherwise a moment keeps the lists to the documents made since its day, in the account's own time.
            $since = $request->changedSince === null || $request->onlyPeople !== null ? null : $request->changedSince->setTimezone(self::zoneOf($offset))->format('Y-m-d');
            $read = DocumentRead::begin($request->outline, $offset, $scopes, $since);
        }
        $zone = self::zoneOf($read->utcOffsetMinutes);
        $top = min($request->limit, AccountApi::DOCUMENT_PAGE_MAXIMUM);
        $records = [];
        while ($calls < self::CALLS_PER_PAGE && count($records) < $request->limit) {
            if ($read->current === false) {
                if ($read->scopes === []) {
                    return new ImportPage($records, null);
                }
                $read = $read->next();

                continue;
            }
            $scope = $read->current;
            if ($read->count === null || $read->listed) {
                $count = $this->api->documentCount($key, $accountId, $documents, $scope, $read->since);
                if ($count instanceof Refusal) {
                    return $count;
                }
                $calls++;
                if ($read->count === null) {
                    $read = $read->counted($count);

                    continue;
                }
                if (count($read->seen) === $read->count && $count === $read->count) {
                    $read = $read->done();

                    continue;
                }
                if ($read->reads >= self::READS_OF_A_LIST) {
                    return self::notWhole($documents, count($read->seen), $count);
                }
                // What was read is not the whole list as the account counts it: the list is read again from its start.
                $read = $read->again($count);

                continue;
            }
            $listed = $this->api->documentPage($key, $accountId, $documents, $scope, $read->position, $top, $read->since);
            if ($listed instanceof Refusal) {
                return $listed;
            }
            $calls++;
            $passed = 0;
            $gave = [];
            foreach ($listed as $document) {
                $cost = $read->outline ? 0 : self::callsToRead($invoices, $document);
                if (count($records) >= $request->limit || $calls + $cost > self::CALLS_PER_PAGE) {
                    break;
                }
                $record = $this->recordOf($request->type, $read->outline, $map, $key, $accountId, $document, $zone);
                if ($record instanceof Refusal) {
                    return $record;
                }
                $calls += $cost;
                if ($record !== null) {
                    $records[] = $record;
                    $gave[] = (int) $record->externalId;
                }
                $passed++;
            }
            $read = $read->passed($passed, $passed === count($listed) && count($listed) < $top, $gave);
        }
        if ($read->current === false && $read->scopes === []) {
            return new ImportPage($records, null);
        }

        return new ImportPage($records, $read->cursor($front));
    }

    /**
     * Read one page of events: the first page asks the account's time zone. An outline, or a read of every
     * event in full, reads the account's list of events synchronously, counted before and after and read
     * again where the two differ, the way invoices are; the list holds past events as well as coming ones
     * and carries neither details nor sessions, and no moment an event last changed, since the account
     * gives none (confirmed against the account). An outline gives each event as the list shows it
     * ({@see EventFields::outline()}), at no call for each, and a full read reads each by its id with its
     * registrations ({@see eventInFull()}); events asked for by their ids are read by id alone, and the
     * cursor carries those still to read. A page stops where an event read in full could take it past
     * {@see CALLS_PER_PAGE}, or where it holds as many records as were asked for. An event the account
     * does not hold when it is read by its id, or whose registrations cannot be read whole, is not
     * answered. A ticket's registration code is received with the event, and none is kept.
     *
     * @param  ImportRequest  $request  What to read: events.
     */
    private function readEvents(ImportRequest $request): ImportPage|Refusal
    {
        $read = null;
        $byId = null;
        if ($request->cursor !== null) {
            $byId = self::eventIdsIn($request->cursor);
            $read = $byId === null ? DocumentRead::fromCursor(self::EVENT_CURSOR, $request->cursor, self::CURSOR_MAXIMUM_BYTES) : null;
            if ($byId === null && $read === null) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this source gave.']);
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
        $calls = 0;
        if ($byId === null && $read === null) {
            $offset = $this->api->utcOffsetMinutes($key, $accountId);
            if ($offset instanceof Refusal) {
                return $offset;
            }
            $this->keepDomain($key, $accountId);
            $calls++;
            if ($request->onlyRecords !== null) {
                $ids = array_values(array_unique(array_map(intval(...), array_filter($request->onlyRecords, static fn (string $id): bool => preg_match('/^\d{1,18}$/', $id) === 1))));
                sort($ids);
                $byId = [$offset, $ids];
            } else {
                $read = DocumentRead::begin($request->outline, $offset, [null]);
            }
        }
        if ($byId !== null) {
            return $this->eventsById($key, $accountId, $byId[0], $byId[1], $request->limit, $calls);
        }

        return $this->eventsListed($key, $accountId, $read, $request->limit, $calls);
    }

    /**
     * One page of the events asked for by their ids, each read in full, and the cursor of those left.
     *
     * @param  string  $key  The key.
     * @param  ?int  $accountId  The account's number.
     * @param  int  $offset  The account's offset from universal time, in minutes.
     * @param  list<int>  $ids  The ids still to read, in order.
     * @param  int  $limit  The most records the page holds.
     * @param  int  $calls  The calls this page has made so far.
     */
    private function eventsById(#[\SensitiveParameter] string $key, ?int $accountId, int $offset, array $ids, int $limit, int $calls): ImportPage|Refusal
    {
        $zone = self::zoneOf($offset);
        $records = [];
        while ($ids !== [] && $calls + self::CALLS_PER_EVENT <= self::CALLS_PER_PAGE && count($records) < $limit) {
            $id = array_shift($ids);
            $record = $this->eventInFull($key, $accountId, $id, $zone, $calls);
            if ($record instanceof Refusal) {
                return $record;
            }
            if ($record !== null) {
                $records[] = $record;
            }
        }

        return new ImportPage($records, $ids === [] ? null : self::EVENT_ID_CURSOR.$offset.':'.implode(',', $ids));
    }

    /**
     * One page of the account's list of events, as outlines or each read in full, held to the list's count
     * as a list of documents is.
     *
     * @param  string  $key  The key.
     * @param  ?int  $accountId  The account's number.
     * @param  DocumentRead  $read  Where the read of the list stands.
     * @param  int  $limit  The most records the page holds.
     * @param  int  $calls  The calls this page has made so far.
     */
    private function eventsListed(#[\SensitiveParameter] string $key, ?int $accountId, DocumentRead $read, int $limit, int $calls): ImportPage|Refusal
    {
        $zone = self::zoneOf($read->utcOffsetMinutes);
        $top = min($limit, AccountApi::DOCUMENT_PAGE_MAXIMUM);
        $records = [];
        while ($calls < self::CALLS_PER_PAGE && count($records) < $limit) {
            if ($read->current === false) {
                if ($read->scopes === []) {
                    return new ImportPage($records, null);
                }
                $read = $read->next();

                continue;
            }
            if ($read->count === null || $read->listed) {
                $count = $this->api->eventCount($key, $accountId);
                if ($count instanceof Refusal) {
                    return $count;
                }
                $calls++;
                if ($read->count === null) {
                    $read = $read->counted($count);

                    continue;
                }
                if (count($read->seen) === $read->count && $count === $read->count) {
                    $read = $read->done();

                    continue;
                }
                if ($read->reads >= self::READS_OF_A_LIST) {
                    return self::notWhole('events', count($read->seen), $count);
                }
                // What was read is not the whole list as the account counts it: the list is read again from its start.
                $read = $read->again($count);

                continue;
            }
            if (! $read->outline && $calls + 1 + self::CALLS_PER_EVENT > self::CALLS_PER_PAGE) {
                break;
            }
            $listed = $this->api->eventPage($key, $accountId, $read->position, $top);
            if ($listed instanceof Refusal) {
                return $listed;
            }
            $calls++;
            $passed = 0;
            $gave = [];
            foreach ($listed as $event) {
                if (count($records) >= $limit || (! $read->outline && $calls + self::CALLS_PER_EVENT > self::CALLS_PER_PAGE)) {
                    break;
                }
                $id = (int) $event['Id'];
                $record = $read->outline
                    ? new ImportedRecord(ImportType::Events, (string) $id, EventFields::outline($event, $zone))
                    : $this->eventInFull($key, $accountId, $id, $zone, $calls);
                if ($record instanceof Refusal) {
                    return $record;
                }
                if ($record !== null) {
                    $records[] = $record;
                }
                // An event not answered in full was still listed, so the list is held to its count with it.
                $gave[] = $id;
                $passed++;
            }
            $read = $read->passed($passed, $passed === count($listed) && count($listed) < $top, $gave);
        }
        if ($read->current === false && $read->scopes === []) {
            return new ImportPage($records, null);
        }

        return new ImportPage($records, $read->cursor(self::EVENT_CURSOR));
    }

    /**
     * One event read in full: by its id, for its description and its registration types, and its
     * registrations by the event, with their details, where alone the account gives each one's guests, and
     * without its waiting list, as one list held to its own count, which leaves the waiting list out as the
     * list does (confirmed against the account), counted and listed again where the two differ; null where
     * the account does not hold it, and null, logged once with the event's id alone, after
     * {@see READS_OF_A_LIST} reads that never agree, so one event never stops a run.
     *
     * @param  string  $key  The key.
     * @param  ?int  $accountId  The account's number.
     * @param  int  $id  The event's id.
     * @param  \DateTimeZone  $zone  The account's time zone.
     * @param  int  $calls  The calls the page has made, counted on by each call this makes.
     */
    private function eventInFull(#[\SensitiveParameter] string $key, ?int $accountId, int $id, \DateTimeZone $zone, int &$calls): ImportedRecord|Refusal|null
    {
        $event = $this->api->event($key, $accountId, $id);
        $calls++;
        if ($event === null || $event instanceof Refusal) {
            return $event;
        }
        for ($reads = 1; ; $reads++) {
            $count = $this->api->registrationCount($key, $accountId, $id);
            $calls++;
            if ($count instanceof Refusal) {
                return $count;
            }
            $registrations = $this->api->registrations($key, $accountId, $id);
            $calls++;
            if ($registrations instanceof Refusal) {
                return $registrations;
            }
            $distinct = count(array_unique(array_map(static fn (array $registration): int => (int) $registration['Id'], $registrations)));
            if ($distinct === $count) {
                return new ImportedRecord(ImportType::Events, (string) $id, EventFields::full($event, $registrations, $zone));
            }
            if ($reads >= self::READS_OF_A_LIST) {
                $this->log->warning('An event\'s registrations did not agree with their count, so the event is not read this run', ['eventId' => $id]);

                return null;
            }
        }
    }

    /**
     * The account's offset and the ids still to read that a cursor of events asked for by their ids
     * carries; null for any other cursor.
     *
     * @param  string  $cursor  The cursor.
     * @return ?array{0: int, 1: list<int>}
     */
    private static function eventIdsIn(string $cursor): ?array
    {
        if (! str_starts_with($cursor, self::EVENT_ID_CURSOR) || strlen($cursor) > self::CURSOR_MAXIMUM_BYTES) {
            return null;
        }
        $parts = explode(':', substr($cursor, strlen(self::EVENT_ID_CURSOR)));
        if (count($parts) !== 2 || preg_match('/^-?\d{1,3}$/', $parts[0]) !== 1 || abs((int) $parts[0]) > 14 * 60) {
            return null;
        }
        $ids = [];
        // Each id alone, since one pattern over many ids runs past the engine's limits.
        foreach (explode(',', $parts[1]) as $id) {
            if (preg_match('/^\d{1,18}$/', $id) !== 1) {
                return null;
            }
            $ids[] = (int) $id;
        }

        return [(int) $parts[0], $ids];
    }

    /**
     * How many calls reading a document from its list in full takes: an invoice that is not voided is read
     * by its id, for its lines; a payment allocated to something is read with its allocations.
     *
     * @param  bool  $invoices  Whether the document is an invoice.
     * @param  array<array-key, mixed>  $document  The document as its list gives it.
     */
    private static function callsToRead(bool $invoices, array $document): int
    {
        if ($invoices) {
            return self::voided($document) ? 0 : 1;
        }
        $allocated = $document['AllocatedValue'] ?? null;

        return (is_int($allocated) || is_float($allocated)) && (float) $allocated === 0.0 ? 0 : 1;
    }

    /**
     * Whether the account voided an invoice, by the day its list gives.
     *
     * @param  array<array-key, mixed>  $document  The invoice as its list gives it.
     */
    private static function voided(array $document): bool
    {
        return is_string($document['VoidedDate'] ?? null) && $document['VoidedDate'] !== '';
    }

    /**
     * One document as a record of the import: as its list shows it in an outline, or read in full, a voided
     * invoice from its list since it needs no lines; null where the account does not hold it or the map
     * reads nothing of it.
     *
     * @param  ImportType  $type  Invoices or payments.
     * @param  bool  $outline  Whether it is given as its list shows it.
     * @param  FieldMap  $map  The field map.
     * @param  string  $key  The key.
     * @param  ?int  $accountId  The account's number.
     * @param  array<array-key, mixed>  $document  The document as its list gives it.
     * @param  \DateTimeZone  $zone  The account's time zone, which its moments are written in.
     */
    private function recordOf(ImportType $type, bool $outline, FieldMap $map, #[\SensitiveParameter] string $key, ?int $accountId, array $document, \DateTimeZone $zone): ImportedRecord|Refusal|null
    {
        $id = (int) $document['Id'];
        if ($type === ImportType::Invoices) {
            if (! $outline && ! self::voided($document)) {
                $whole = $this->api->document($key, $accountId, AccountApi::INVOICES, $id);
                if ($whole instanceof Refusal || $whole === null) {
                    return $whole;
                }
                $document = $whole;
            }
            $fields = $map->invoice($document);
        } else {
            $allocations = [];
            if (! $outline && self::callsToRead(false, $document) > 0) {
                $allocations = $this->api->allocations($key, $accountId, $id);
                if ($allocations instanceof Refusal) {
                    return $allocations;
                }
            }
            $fields = $map->payment($document, $allocations);
        }
        $changedAt = self::moment($document['UpdatedDate'] ?? null, $zone) ?? self::moment($document['CreatedDate'] ?? null, $zone);

        return $fields === null ? null : new ImportedRecord($type, (string) $id, $fields, $changedAt);
    }

    /**
     * The refusal of a list that could not be shown whole: the run then fails and lists nothing as gone (MIG-3).
     *
     * @param  string  $what  What the list holds.
     * @param  int  $read  How many distinct ones were read.
     * @param  int  $counted  How many the account counts.
     */
    private static function notWhole(string $what, int $read, int $counted): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, "The account's list of {$what} could not be shown whole: after ".self::READS_OF_A_LIST." reads it gave {$read} where the account counts {$counted}, so nothing is taken as gone.", 'A list read from the account did not hold as many as the account counted, read after read.');
    }

    /**
     * The refusal of a read of contacts given up: one contact did not answer in time, after pages of each
     * size tried did not.
     *
     * @param  non-empty-list<int>  $tried  The sizes tried, largest first, the last of them 1.
     */
    private static function givenUp(array $tried): Refusal
    {
        $sizes = count($tried) === 1 ? (string) $tried[0] : implode(', ', array_slice($tried, 0, -1)).' and '.$tried[count($tried) - 1];

        return new Refusal(RefusalCode::Unavailable, "The account did not answer in time even for one contact, so the read is given up. Pages of {$sizes} contacts were tried.", 'The account did not answer a page of contacts in time at any size down to one contact.');
    }

    /**
     * The count and the reads of a cursor of a page that counts the contacts or reads their ids, or null
     * for any other cursor.
     *
     * @param  string  $front  {@see COUNTED_CURSOR} or {@see RECOUNT_CURSOR}.
     * @param  string  $cursor  The cursor.
     * @return ?array{0: int, 1: int, 2: ?string} The count; how many times the list has been read, this one
     *                                            included; and the day the contacts' profile last changed on or
     *                                            after, as every page of the read filters them, or null for every contact.
     */
    private static function countedIn(string $front, string $cursor): ?array
    {
        if (preg_match('/^'.preg_quote($front, '/').'(\d{1,9}):([1-9])(?::(\d{4}-\d{2}-\d{2}))?$/', $cursor, $match) !== 1) {
            return null;
        }
        $day = isset($match[3]) ? $match[3] : null;
        if ($day !== null && ! DocumentRead::isDay($day)) {
            return null;
        }

        return [(int) $match[1], (int) $match[2], $day];
    }

    /**
     * The cursor of the ids still to read, with how many the next page reads, the sizes that did not
     * answer in time since the last page that did, how many pages in a row answered quickly, and the least
     * size a page of this read answered at: the ids packed, since it holds every one of them.
     *
     * @param  string  $front  The front of a cursor of its type.
     * @param  non-empty-list<int>  $ids  The ids, in the order they are read.
     * @param  int  $size  How many the next page reads, 1 to {@see AccountApi::PAGE_MAXIMUM}.
     * @param  list<int>  $tried  The sizes that did not answer in time, largest first; empty after a page that answered.
     * @param  int  $quick  How many pages in a row answered inside {@see QUICK_SECONDS}, below {@see QUICK_PAGES_TO_GROW}.
     * @param  ?int  $least  The least size a page of this read answered at, 1 to {@see AccountApi::PAGE_MAXIMUM}; null before any page answered.
     */
    private static function cursorOf(string $front, array $ids, int $size, array $tried, int $quick, ?int $least): string
    {
        $packed = gzdeflate(implode(',', $ids), 9);

        return $front.$size.':'.implode('.', $tried).':'.$quick.':'.($least ?? '').':'.rtrim(strtr(base64_encode($packed === false ? '' : $packed), '+/', '-_'), '=');
    }

    /**
     * What a cursor of contacts this source gave carries: how many the next page reads, the sizes that did
     * not answer in time, the ids still to read, how many pages in a row answered quickly, and the least
     * size a page of the read answered at, or null before any did; null for a cursor it did not give.
     *
     * @param  string  $cursor  The cursor.
     * @return ?array{0: int, 1: list<int>, 2: list<int>, 3: int, 4: ?int}
     */
    private static function pagedIn(string $cursor): ?array
    {
        if (preg_match('/^'.preg_quote(self::CURSOR, '/').'(\d{1,3}):((?:\d{1,3}(?:\.\d{1,3}){0,9})?):(\d):(\d{1,3})?:([A-Za-z0-9_-]+)$/', $cursor, $match) !== 1) {
            return null;
        }
        $size = (int) $match[1];
        $quick = (int) $match[3];
        $least = $match[4] === '' ? null : (int) $match[4];
        if ($size < 1 || $size > AccountApi::PAGE_MAXIMUM || $quick >= self::QUICK_PAGES_TO_GROW || ($least !== null && ($least < 1 || $least > AccountApi::PAGE_MAXIMUM))) {
            return null;
        }
        $ids = self::idsIn($match[5]);

        return $ids === null ? null : [$size, $match[2] === '' ? [] : array_map(intval(...), explode('.', $match[2])), $ids, $quick, $least];
    }

    /**
     * The ids packed in a cursor this source gave, or null for what it did not pack.
     *
     * @param  string  $text  The packed ids, as the cursor carries them.
     * @return ?list<int>
     */
    private static function idsIn(string $text): ?array
    {
        $packed = base64_decode(strtr($text, '-_', '+/'), true);
        $unpacked = $packed === false || $packed === '' ? false : @gzinflate($packed, self::CURSOR_MAXIMUM_BYTES);
        if (! is_string($unpacked)) {
            return null;
        }
        $ids = [];
        // Each id alone, since one pattern over the ids of a whole account runs past the engine's limits.
        foreach (explode(',', $unpacked) as $id) {
            if (preg_match('/^\d{1,18}$/', $id) !== 1) {
                return null;
            }
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * The time zone of an offset from universal time.
     *
     * @param  int  $minutes  The offset, in minutes.
     */
    private static function zoneOf(int $minutes): \DateTimeZone
    {
        return new \DateTimeZone(sprintf('%s%02d:%02d', $minutes < 0 ? '-' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60));
    }

    /**
     * A moment as the account writes one, or null: one that carries its offset is read by it, and one
     * that carries none is in the account's own time zone.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value as the API gives it.
     * @param  ?\DateTimeZone  $zone  The account's time zone; null where every moment read carries its offset.
     */
    private static function moment(string|int|float|bool|array|null $value, ?\DateTimeZone $zone): ?\DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value, $zone ?? new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
