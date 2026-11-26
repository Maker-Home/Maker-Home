<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Permissions\StartingRoles;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\MissingTable;

/**
 * An id of none is answered as the refusal codes' rule says (SEC-10, the design's sections 1, 2 and 5): every
 * operation whose path names a record, asked by every type of caller of the table of holders with each id replaced
 * in turn ({@see MissingTable}), answers `404:notFound` exactly where the rule says, and every other cell is a
 * refusal of 403 (401 for a caller with no credential the path asks). A caller the table of holders refused before
 * the records, for the record the world chose, is refused so for none. The rule is worked out from the contract, the starting roles and the resolvers' `partOf()`, never
 * from what the code answers:
 *
 * - a public operation, and one declared for the caller's own records (`x-ownRecords`) to a caller not refused
 *   before its records (as the table of holders has it), answers 404;
 * - a part of the parameter before it (its resolver's `partOf()`), named under a parent the caller reaches, answers
 *   404; the caller reaches the parent where it is permitted it: a starting role holding the operation's key, the
 *   system admin where the key is one a role can be given, a token of the system admin's with the role's powers
 *   where its scope is among the operation's, or a relationship of the operation's `x-builtIn.for`;
 * - any other parameter, and a record the body names, is judged as a first record: 404 only to a caller who holds
 *   the operation's key for every record (the first of those above, never a relationship) and, on an operation
 *   about its path's person (`x-namesPerson`), the key that shows each class it names; else 403.
 *
 * The callers that hold a key for every record otherwise than by a starting role, the parameters that name no
 * record to judge, and the cells the rule cannot decide are named below with their reasons, for the landing's
 * reading.
 *
 * A badly shaped id is answered as one of none, and a real record of a part's type under another parent is
 * answered as one of none, cell by cell. Wherever a caller is refused 403 for the record the world chose, the
 * refusal for an id of none is the same but for the request's id: so a caller without the key, a holder who does not
 * see the person, and one whose second factor is not live learn nothing from it. A caller refused 403 for the record
 * and answered 404 for none, who does not hold the operation's key for every record by the reckoning above, is a
 * fault wherever the rule would allow the 404, unless a list below names the cell with its reason: the two answers
 * tell the record from none.
 *
 * A narrowed personal token holds the operation's key for every record only where its choice gives the key's area,
 * reading or changing: what the token reaches, not what its person does.
 *
 * It asks every operation that names a record about two hundred times, so it is in the group slow.
 * `MH_MISSING_WRITE` writes `missing.tsv` from the code instead; `MH_HOLDERS_ONLY` asks only the operations whose
 * name it matches, and then the file is not compared.
 */
#[Group('slow')]
final class MissingTableTest extends MissingTable
{
    /** The refusals a caller is given only where it may know the record is there (the design's section 6). */
    private const array KEPT_FOR_A_RECORD = ['audienceExcludes'];

    /**
     * The cells the rule above cannot decide, each expected as written with its reason, by operation, then the
     * parameter replaced and the caller.
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    private const array DECIDED = [
        'revokePersonalToken' => [
            'personalTokenId rel:student' => ['404:notFound', 'the instructor the world makes asks about their own person, so stands in own, which is of for, to the token\'s parent: a part under a parent reached (as the table of holders\' named cell)'],
        ],
        'endSignInSession' => [
            'signInSessionId rel:student' => ['404:notFound', 'the instructor the world makes asks about their own person, so stands in own, which is of for, to the session\'s parent: a part under a parent reached'],
        ],
    ];

    /**
     * The callers that hold the operation's key for every record, or reach the parent, otherwise than by a starting
     * role (the rule above reads the starting roles alone), so an id of none is answered them 404, by operation (or
     * operation and parameter where it is one part alone) and caller, with the reason. Named for the landing's reading, as the table of holders names the directory's.
     *
     * @var array<string, array{0: list<string>, 1: string}>
     */
    private const array HOLD_OTHERWISE = [
        'readWebsiteDirectoryEntry' => [['rel:own', 'rel:payer', 'rel:householdAdult', 'rel:householdUnder18', 'goodStanding'], 'a member in good standing holds the directory\'s key for every record (DIR-1)'],
        'readWebsiteDirectoryPhoto' => [['rel:own', 'rel:payer', 'rel:householdAdult', 'rel:householdUnder18', 'goodStanding'], 'a member in good standing holds the directory\'s key for every record (DIR-1)'],
        'readTool' => [['rel:own', 'rel:payer', 'rel:householdAdult', 'rel:householdUnder18', 'rel:audience', 'rel:instructor', 'rel:courseInstructor', 'rel:student', 'goodStanding', 'key:listTools', 'certification:accessView'], 'a member in good standing holds access.tool.view for every tool (x-builtIn for goodStanding), as do the key and the certification given it'],
        'readCoursePicture coursePictureId' => [['goodStanding', 'rel:courseInstructor'], 'the member in good standing, and the course\'s instructor the world makes, who is one, are in the course\'s audience, which is of for, so reach the picture\'s parent (both are answered the real picture)'],
        'setPersonCourseFields' => [['boardMember', 'membership', 'frontDesk'], 'their roles set, for every person, each field a course may list, so they hold members.courseField.edit for every person (PermissionFunction::holdsForEveryRecordUnstamped, as reach() answers): a real person is answered them past the records'],
        'readArea' => [['certification:accessView'], 'the certification gives access.area.view for every record'],
        'readHardware' => [['certification:accessView'], 'the certification gives the hardware\'s view for every record'],
        'readCertification' => [['rel:certificationSteward'], 'a steward holds the certification\'s permissions for every record (the world\'s steward holds their permission for every record)'],
        'changeCertification' => [['rel:certificationSteward'], 'as readCertification'],
        'deleteCertification' => [['rel:certificationSteward'], 'as readCertification'],
        'createCertificationDocument' => [['rel:certificationSteward'], 'as readCertification'],
        'addItemUnit' => [['rel:agreementManager'], 'the world\'s agreement manager holds a role whose items\' and referrals\' permissions are for every record'],
        'changeItemUnit' => [['rel:agreementManager'], 'as addItemUnit'],
        'confirmUnitEmpty' => [['rel:agreementManager'], 'as addItemUnit'],
        'listItemUnits' => [['rel:agreementManager'], 'as addItemUnit'],
        'listItemWaitlistEntries' => [['rel:agreementManager'], 'as addItemUnit'],
        'readItemUnit' => [['rel:agreementManager'], 'as addItemUnit'],
        'retireItemUnit' => [['rel:agreementManager'], 'as addItemUnit'],
        'readReferral' => [['rel:agreementManager'], 'as addItemUnit'],
        'setDocumentSigning' => [['rel:agreementManager'], 'a manager of agreements holds messages.documentSigning.edit for every record'],
        'clearDocumentSigning' => [['rel:agreementManager'], 'as setDocumentSigning'],
    ];

    /**
     * The parameters that name no record to be judged: a value the call makes or a key its input checks, with the
     * reason; their rows are measured and written, not held to the rule.
     *
     * @var array<string, string>
     */
    private const array NOT_A_RECORD = [
        'addDocumentFile documentFileName' => 'the name of the file the call adds',
        'changeTaxClass taxClassKey' => 'the key of the tax class the call sets, made where there is none',
        'uploadHardwareRelease releaseVersion' => 'the version of the release the call uploads',
        'readSearchNeighbors resultId' => 'a search result is the caller\'s own and judged in the operation\'s own code after its input (the design\'s sections 4 and 7), and the world\'s call has no input it takes',
        'tieChatAccount pluginId' => 'the plugin is the operation\'s own read of its body, inside the transaction after the person\'s tag, as on the main line, whose code and order are the same: with the tag the tool reads for the plugin it names, a plugin of none is answered 412 there too',
        'readHardwareReleaseProgram releaseVersion' => 'a caller that is no hardware has no credential of /hardware/current and is answered 401 before its path is read (section 4)',
        'readHardwareReleaseStatement releaseVersion' => 'as readHardwareReleaseProgram',
    ];

    /**
     * The operations of the website directory, switched off until its form is decided again (DIR-1 to DIR-5): their
     * rows stay in missing.tsv, and none of theirs is compared while the API does not offer them.
     *
     * @var list<string>
     */
    private const array SWITCHED_OFF = ['changeWebsiteDirectoryListing', 'readWebsiteDirectoryEntry', 'readWebsiteDirectoryListing', 'readWebsiteDirectoryPhoto', 'searchWebsiteDirectory'];

    /**
     * The operations missing.tsv has no measured rows of, each with why: they are neither held to the rule nor
     * compared. Ending a tool session is a gap of the measuring: the world held no tool session when the table was
     * written, and the table of holders allows its cells by SEC-10.
     *
     * @var array<string, string>
     */
    private const array NOT_MEASURED = ['endToolSession' => 'the world held no tool session when missing.tsv was written'];

    /**
     * The cells of missing.tsv a ruling moves, by row and caller, each with the answer now and the reason: they are
     * compared with that answer in place of the file's.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array MOVED_BY_RULING = [
        "registerForEvent\t-\tbase rel:payer" => ['422:unknownReference', 'registering a family, sections 3 and 4: the payer of the household registers its people, and a body naming the path\'s person is refused as for the person'],
        "registerForEvent\t-\tbase rel:householdAdult" => ['422:unknownReference', 'registering a family, sections 3 and 4: an adult of the household registers its people, and a body naming the path\'s person is refused as for the person'],
        "changePersonDateOfBirth\t-\tbase rel:own" => ['412:changedSinceRead', 'PRM-10: a person gives their own date of birth once, on their profile; the caller is permitted and is answered for the tag the table sends, as the roles that hold the permission are'],
        "changePersonDateOfBirth\t-\tbase rel:student" => ['412:changedSinceRead', 'PRM-10: a person gives their own date of birth once, on their profile; the caller is permitted and is answered for the tag the table sends, as the roles that hold the permission are'],
        "changePersonDateOfBirth\t-\tbase token:membersChange" => ['403:permissionMissing', 'PRM-10: giving one\'s own date of birth is a member\'s own act, so a token narrowed to member changes reaches the operation and is refused for the permission; it is refused either way'],
        "changePersonDateOfBirth\tpersonId\tnone token:membersChange" => ['403:permissionMissing', 'PRM-10: giving one\'s own date of birth is a member\'s own act, so a token narrowed to member changes reaches the operation and is refused for the permission; it is refused either way'],
        "changePersonDateOfBirth\tpersonId\tbadlyShaped token:membersChange" => ['403:permissionMissing', 'PRM-10: giving one\'s own date of birth is a member\'s own act, so a token narrowed to member changes reaches the operation and is refused for the permission; it is refused either way'],
    ];

    /** The operations whose shared record refuses its reader with its own words (the design's section 6). */
    private const array SHARED_RECORD = ['changeSavedView', 'removeSavedView'];

    /** @var array<string, array<string, mixed>> The contract's operations, by id. */
    private array $operations = [];

    /** @var array<string, list<string>> Each starting role's permissions, by its key. */
    private array $roles = [];

    public function test_an_id_of_none_is_answered_as_the_rule_says(): void
    {
        if (getenv('MH_MISSING_WRITE') !== false) {
            $this->writeMissing();

            return;
        }
        $rows = $this->measureMissing();
        $this->operations = self::operationsOf($this->contract());
        foreach (StartingRoles::all() as $role) {
            $this->roles[(string) StartingRoles::keyOf($role->name)] = array_map(static fn (Permission $permission): string => $permission->value, $role->permissions);
        }
        $holders = $this->table()['rows'];
        $wrong = [];
        foreach ($rows as $name => $cells) {
            [$asker, $parameter, $type] = explode("\t", $name);
            if ($type === self::BASE || $type === self::HIDDEN || isset(self::NOT_MEASURED[$asker])) {
                continue;
            }
            $none = $rows[self::rowName($asker, $parameter, self::NONE)] ?? [];
            $base = $rows[self::rowName($asker, '-', self::BASE)] ?? [];
            foreach ($cells as $column => $cell) {
                if ($cell === '-' || str_starts_with($cell, 'thrown:') || isset(self::NOT_A_RECORD[$asker.' '.$parameter])) {
                    continue;
                }
                $line = $asker.' | '.$parameter.' | '.$type.' | '.$column.' | '.$cell;
                if ($type === self::OTHER_PARENT) {
                    if ($cell !== ($none[$column] ?? null)) {
                        $wrong[] = $line.' | answered otherwise than an id of none: '.($none[$column] ?? '-');
                    }

                    continue;
                }
                $decided = self::DECIDED[$asker][$parameter.' '.$column][0] ?? (in_array($column, self::HOLD_OTHERWISE[$asker][0] ?? self::HOLD_OTHERWISE[$asker.' '.$parameter][0] ?? [], true) ? '404:notFound' : null);
                $notFound = $decided === null ? $this->expectsNotFound($asker, $parameter, $column, $holders[$asker][$column] ?? null) : str_starts_with($decided, '404');
                if ($notFound !== ($cell === '404:notFound') || (! $notFound && preg_match('/^40[13]/', $cell) !== 1)) {
                    $wrong[] = $line.' | expected '.($notFound ? '404:notFound' : 'a 403');
                }
                $before = $base[$column] ?? '-';
                if ($type === self::NONE && $decided === null && $cell === '404:notFound' && str_starts_with($before, '403') && ! in_array(explode(':', $before)[1] ?? '', self::KEPT_FOR_A_RECORD, true) && $this->toldApart($asker, $column)) {
                    $wrong[] = $line.' | refused 403 for the record and answered 404 for none, by a caller without the operation\'s key for every record';
                }
                if ($type === self::NONE && str_starts_with($before, '403') && str_starts_with($cell, '403') && ! in_array(explode(':', $before)[1] ?? '', self::KEPT_FOR_A_RECORD, true) && ! in_array($asker, self::SHARED_RECORD, true)) {
                    $record = self::withoutRequestId($this->refusals[self::rowName($asker, '-', self::BASE)][$column] ?? []);
                    $missing = self::withoutRequestId($this->refusals[$name][$column] ?? []);
                    if ($record !== $missing) {
                        $wrong[] = $line.' | its refusal differs from the record\'s: '.json_encode($record).' against '.json_encode($missing);
                    }
                }
            }
        }

        if (getenv('MH_HOLDERS_ONLY') === false) {
            $written = $this->missingTable();
            foreach ($rows + $written as $name => $cells) {
                if (in_array(explode("\t", $name, 2)[0], self::SWITCHED_OFF, true) || isset(self::NOT_MEASURED[explode("\t", $name, 2)[0]])) {
                    continue;
                }
                foreach (array_diff_assoc($cells, $written[$name] ?? []) + array_diff_assoc($written[$name] ?? [], $cells) as $column => $cell) {
                    if (($rows[$name][$column] ?? null) === (self::MOVED_BY_RULING[$name.' '.$column][0] ?? false)) {
                        continue;
                    }
                    $wrong[] = str_replace("\t", ' | ', $name).' | '.$column.' | '.($rows[$name][$column] ?? '-').' | missing.tsv has '.($written[$name][$column] ?? '-');
                }
            }
        }

        $this->assertSame([], $wrong, 'Each cell of an id of none answered otherwise than the rule says, or than missing.tsv (written from the code with MH_MISSING_WRITE once a change is meant): asker | parameter | type | caller | now | why.');
    }

    /**
     * Whether the rule answers a caller `404:notFound` for an id of none in place of a parameter's record.
     *
     * @param  string  $asker  The asker, which is its operation.
     * @param  string  $parameter  The parameter replaced, of the path or the body.
     * @param  string  $column  The caller's column.
     * @param  ?string  $holder  The caller's cell of the table of holders for the operation, null where it has none.
     */
    private function expectsNotFound(string $asker, string $parameter, string $column, ?string $holder): bool
    {
        $operation = $this->operations[$asker] ?? [];
        $key = (string) ($operation['x-permission'] ?? '');
        $scopes = (array) ($operation['x-scopes'] ?? []);
        if (str_starts_with($column, 'token:') && $scopes !== [] && array_intersect(explode('+', substr($column, 6)), $scopes) === []) {
            return false;
        }
        if ($key === 'public') {
            return true;
        }
        if ((bool) ($operation['x-ownRecords'] ?? false)) {
            return $holder === null || preg_match('/^40[13]/', $holder) !== 1;
        }
        $holds = $this->holdsForEveryRecord($column, $key);
        // A caller the table of holders has refused before the records, for the record the world chose, is refused
        // so for none, unless it now holds the key for every record.
        if (! $holds && $holder !== null && preg_match('/^40[13]/', $holder) === 1) {
            return false;
        }
        preg_match_all('/\{(\w+)\}/', (string) ($operation['path'] ?? ''), $names);
        $before = array_slice($names[1], 0, (int) array_search($parameter, $names[1], true));
        $parent = $this->partOf($parameter);
        if ($parent !== null && in_array($parent, $before, true)) {
            return $holds || (str_starts_with($column, 'rel:') && in_array(substr($column, 4), (array) ($operation['x-builtIn']['for'] ?? []), true));
        }
        foreach ((array) ($operation['x-namesPerson'] ?? []) as $class) {
            $holds = $holds && $this->holdsForEveryRecord($column, VisibilityClass::from((string) $class)->seenWith()->value, false);
        }

        return $holds;
    }

    /**
     * Whether a caller refused 403 for the record and answered 404 for none on an operation tells the two apart: it
     * is neither public nor for the caller's own records, and the caller does not hold its key for every record.
     *
     * @param  string  $asker  The asker, which is its operation.
     * @param  string  $column  The caller's column.
     */
    private function toldApart(string $asker, string $column): bool
    {
        $operation = $this->operations[$asker] ?? [];
        $key = (string) ($operation['x-permission'] ?? '');

        return $key !== 'public' && ! (bool) ($operation['x-ownRecords'] ?? false) && ! $this->holdsForEveryRecord($column, $key);
    }

    /**
     * Whether a caller's column holds a key for every record by the starting roles: a starting role whose list
     * holds it, the system admin where it is a key a role can be given, or a token of the system admin's with the
     * role's powers, whose choice gives the area of the operation's own key, for reading or changing.
     *
     * @param  string  $column  The caller's column.
     * @param  string  $key  The key, empty where the operation asks none of the catalogue.
     * @param  bool  $ownKey  Whether it is the operation's own key, which a token reaches only through its choice; the key
     *                        that shows a class of a person is held by the token's person, as the person sees it.
     */
    private function holdsForEveryRecord(string $column, string $key, bool $ownKey = true): bool
    {
        $holder = str_starts_with($column, 'token:') && str_ends_with($column, '+rolePowers') ? 'systemAdmin' : $column;
        if ($key === '' || ! isset($this->roles[$holder])) {
            return false;
        }
        if ($ownKey && $holder !== $column && ! in_array(substr($column, 6, -strlen('+rolePowers')), [$this->areaOf($key).'Read', $this->areaOf($key).'Change'], true)) {
            return false;
        }
        if ($holder !== 'systemAdmin') {
            return in_array($key, $this->roles[$holder], true);
        }
        $entry = $this->contract()['x-catalogues']['permissions'][$key] ?? null;

        return is_array($entry) && ! (bool) ($entry['builtIn'] ?? false);
    }

    /**
     * The area of a key: its first word.
     *
     * @param  string  $key  The key.
     */
    private function areaOf(string $key): string
    {
        return explode('.', $key)[0];
    }

    /**
     * A refusal without its request's id, at any depth.
     *
     * @param  array<mixed>  $refusal  The refusal, decoded.
     * @return array<mixed>
     */
    private static function withoutRequestId(array $refusal): array
    {
        unset($refusal['requestId']);
        foreach ($refusal as $field => $value) {
            if (is_array($value)) {
                $refusal[$field] = self::withoutRequestId($value);
            }
        }

        return $refusal;
    }

    /**
     * Each operation of the contract by its id.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @return array<string, array<string, mixed>>
     */
    private static function operationsOf(array $contract): array
    {
        $found = [];
        foreach ((array) $contract['paths'] as $path => $item) {
            foreach ((array) $item as $operation) {
                if (is_array($operation) && isset($operation['operationId'])) {
                    $found[(string) $operation['operationId']] = [...$operation, 'path' => (string) $path];
                }
            }
        }

        return $found;
    }
}
