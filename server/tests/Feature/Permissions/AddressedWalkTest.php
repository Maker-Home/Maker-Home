<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\ResolveInputIds;
use App\Models\People\Person;
use App\Support\Api\InputIdNames;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Contract\PersonCheckedByOperation;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\BodyIdFields;
use Tests\Support\Api\RouteWalk;
use Tests\Support\Permissions\Holders\HolderAsker;
use Tests\Support\Permissions\Holders\HolderWorldTestCase;
use Tests\Support\Roles\GrantsPermissions;

/**
 * A record a call addresses is judged before anything is done with it (docs/design.md PRM-15, SEC-10, API-1),
 * walked over every operation through the real stack, as the caller who holds what the operation declares and
 * nothing that reads the addressed record.
 *
 * The path: every operation whose path names a person (`{personId}`), that declares its person and a permission a
 * role is given, and that is not one of the operations kept from the person check ({@see RouteWalk::notNamingPerson()}),
 * is asked on the world's person by a fresh person whose one role holds the operation's permission, the keys its own
 * code asks a second time and the key that shows each class it declares, but not the permission to view people. It
 * is refused, 403, and refused alike, status, code and body but for the request's id, for an id of none.
 *
 * The body: every operation the world calls with a body that names a record by an id under a name the one table
 * lists ({@see InputIdNames}), at any depth, and that its request does not leave to its own code, is asked by an
 * admin with that id replaced by an id of none, and is answered 422 `unknownReference`, naming the field by its full
 * path ({@see ResolveInputIds}). A person a body names, a person the operation checks by its own rule included, is
 * answered alike whether out of the caller's reach or none. Every such id is then asked as a real record and as an
 * id of none by every type of caller the world has, for every value of the request's `action` or `type`, and, by
 * the callers signed in with a role, with each header a call needs left out: wherever the real record is refused
 * before it is used, by a step or by the operation's own code, the id of none is answered alike.
 *
 * An operation a walk cannot ask fails it, unless the one table of operations the world cannot call names it with
 * why ({@see self::NOT_CALLED}).
 *
 * It loads the whole sample set and asks every such operation a few times, so it is in the group slow. It holds a rule
 * over the whole contract, so it is in the group rules, which `mh test rules` runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class AddressedWalkTest extends HolderWorldTestCase
{
    use GrantsPermissions;

    /**
     * What a body needs beside a person it names, for the operations whose world body names none and would be
     * refused as invalidArgument with one alone: each field set, or left out where null. Test data only: which
     * operations are asked is found by walking the contract.
     */
    private const array BESIDE_A_PERSON = [
        'checkAccess' => ['action' => 'ask', 'toolId' => '@toolId', 'credential' => null],
        'recordPaperSignature' => ['guardianNameAsSigned' => 'Holders Guardian'],
    ];

    /** The fields of a body whose enumerated values are each asked, as what the call asks may change what it refuses first. */
    private const array ENUMERATED = ['action', 'type'];

    /** The tokens of the keys of each type of hardware the world makes. */
    private const array HARDWARE = ['reader', 'checkInTablet', 'wallDisplay'];

    /** @var list<RefusalCode> The refusals given before a record a body names is used: the steps' own, whatever the operation. */
    private const array BEFORE_A_RECORD = [
        RefusalCode::NoCredential, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::NotFound, RefusalCode::InvalidArgument,
        RefusalCode::IdempotencyKeyNeeded, RefusalCode::IfMatchNeeded, RefusalCode::ChangedSinceRead, RefusalCode::ReauthenticationNeeded,
        RefusalCode::OverLimit, RefusalCode::AddressNotAllowed, RefusalCode::HttpsRequired,
    ];

    /**
     * The operations the world cannot call, each with why. Every other operation a walk cannot ask fails it.
     *
     * @var array<string, string>
     */
    private const array NOT_CALLED = [
        'applyToTeach' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'grantRole' => 'Giving a role asks the global admin permission, which the walk\'s admin, made of what a role can be given, does not hold.',
        'joinItemWaitlist' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'offerToTeach' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'registerForSession' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'replacePaymentMethod' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'requestSession' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'requestSessionChange' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'savePaymentMethod' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'scheduleClass' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'signAgreement' => 'A person\'s own act, on their own record or one they relate to: the admin is refused it on the world\'s record before its input; the walk of every caller asks it.',
        'createSession' => 'The world\'s body is refused for its member price before its ids are read; the walk of every caller asks it alike.',
        'changeSession' => 'Its listing choices name a plugin that publishes listings, and the world installs none.',
        'setLegacySubscriptionMembership' => 'The sample set makes no legacy subscription, since no payment plugin of the world reports one.',
        'readPersonImportRefresh' => 'The sample set imports nothing from the old system, so no person has an import to refresh.',
        'readCreditPayoutOrderNeighbors' => 'A credit is paid out by a refund order of a charge, and the sample set takes no payment through a charge.',
        'setTaskAssignee' => 'An item is assigned to a person whom the caller need not be able to read: every signed-in caller is given a mention of every person, so the assignee is named to them anyway, and the operation checks only that the person works the task list, refusing one who does not and an id of nobody alike (QUE-2; TaskOperationsTest).',
    ];

    /**
     * The operations whose body names a person the caller need not be able to read, each with its reason: the
     * person test does not ask them.
     *
     * @var array<string, string>
     */
    private const array PERSON_NOT_READ = [
        'setTaskAssignee' => self::NOT_CALLED['setTaskAssignee'],
    ];

    /** @var array<string, string> The token of each caller made, by the permissions it holds. */
    private array $holders = [];

    /** The token of the caller who holds everything but reading people; null until made. */
    private ?string $notReadingPeople = null;

    /** The public id of that caller's own record. */
    private string $ownId = '';

    /** The id of the person the world chooses for everyone; null until read. */
    private ?string $worldPerson = null;

    /** @var ?list<array{0: string, 1: HolderAsker, 2: ?array<string, string>, 3: string, 4: bool}> The ids of the bodies, once walked. */
    private ?array $bodyIds = null;

    public function test_a_person_the_path_names_is_refused_alike_whether_real_or_none_to_a_caller_who_does_not_read_people(): void
    {
        $askers = $this->operationAskers();
        $givable = array_map(static fn (Permission $permission): string => $permission->value, self::everyPermissionARoleCanBeGranted());
        $kept = RouteWalk::notNamingPerson();
        $readsPeople = [Permission::MembersPersonView->value, Permission::MembersPersonMineView->value];
        $unasked = [];
        $wrong = [];
        $asked = 0;
        foreach ($this->contractOperations() as $operationId => $operation) {
            $permission = $operation['x-permission'] ?? null;
            if (! isset($operation['x-namesPerson']) || isset($kept[$operationId]) || ! in_array($permission, $givable, true) || in_array($permission, $readsPeople, true) || ($operation['x-firstParty'] ?? false) === true) {
                continue;
            }
            $asker = $askers[$operationId] ?? null;
            if ($asker === null || ! in_array('personId', $asker->parameters(), true)) {
                continue;
            }
            $values = $this->chosen($asker);
            if ($values === null) {
                $unasked[] = $operationId.': the world holds no person for its path';

                continue;
            }
            $asked++;
            $keys = [(string) $permission, ...array_map('strval', (array) ($operation['x-alsoAsks'] ?? []))];
            foreach ((array) $operation['x-namesPerson'] as $class) {
                $keys[] = VisibilityClass::from((string) $class)->getVisibilityPermission()->value;
            }
            $token = $this->holding(array_values(array_diff(array_intersect(array_unique($keys), $givable), $readsPeople)));
            $real = $this->answerAs($asker, $token, $values);
            $none = $this->answerAs($asker, $token, [...$values, 'personId' => self::noRecord('personId')]);
            if (! str_starts_with($real['answer'], '403') || $real['answer'] !== $none['answer'] || self::withoutRequestId($real['error']) !== self::withoutRequestId($none['error'])) {
                $wrong[] = $operationId.' | real '.$real['answer'].' | none '.$none['answer'];
            }
        }

        $this->assertGreaterThan(50, $asked, 'The operations whose path names a person were found.');
        $this->assertSame([], $wrong, 'Each operation that answers a person its caller does not read otherwise than a refusal alike for an id of none: operation | real | none.');
        $this->assertEveryOperationAsked($unasked);
    }

    public function test_an_id_of_none_in_a_body_is_answered_unknown_reference_on_its_field(): void
    {
        $askers = $this->operationAskers();
        $unasked = [];
        $wrong = [];
        $asked = 0;
        $admin = $this->holding(array_map(static fn (Permission $permission): string => $permission->value, self::everyPermissionARoleCanBeGranted()));
        foreach ($askers as $operationId => $asker) {
            $body = $asker->body;
            if ($body === null || $asker->method === 'GET') {
                continue;
            }
            $declared = $this->declaredOf($asker->operationId);
            $paths = array_values(array_filter(self::idPaths($body), static function (string $path) use ($declared): bool {
                $parts = explode('.', $path);
                $key = is_numeric(end($parts)) ? (string) prev($parts) : (string) end($parts);
                $pattern = (string) preg_replace('/\.\d+(?=\.|$)/', '.*', $path);

                return InputIdNames::parameterOf($key) !== null && ! ResolveInputIds::isDeclared($declared, $pattern) && ! ResolveInputIds::isDeclared($declared, (string) preg_replace('/\.\*$/', '', $pattern));
            }));
            if ($paths === []) {
                continue;
            }
            $values = $this->chosen($asker);
            if ($values === null) {
                $unasked[] = $operationId.': the world holds no record for its path';

                continue;
            }
            foreach ($paths as $path) {
                $asked++;
                $changed = new HolderAsker($asker->name, $asker->operationId, $asker->method, $asker->path, $asker->ifMatch, $asker->type, $asker->what, self::replaced($body, explode('.', $path), self::noRecord('personId')));
                $answer = $this->answerAs($changed, $admin, $values);
                if (preg_match('/^40[13]/', $answer['answer']) === 1) {
                    $unasked[] = $operationId.': the admin is refused it before its input, '.$answer['answer'];

                    continue;
                }
                $fields = is_array($answer['error']['fields'] ?? null) ? array_keys($answer['error']['fields']) : [];
                if ($answer['answer'] === '400:invalidArgument' && ! in_array($path, $fields, true)) {
                    $unasked[] = $operationId.': the world\'s body is refused as invalidArgument for '.implode(',', $fields);

                    continue;
                }
                if ($answer['answer'] === '422:unknownReference' && in_array($path, $fields, true)) {
                    continue;
                }
                // The operation refused the call before it took the record, for the state of the path's record or of
                // another it names: it refuses the world's own record alike, or the id of none is not answered as it.
                $real = $this->answerAs($asker, $admin, $values);
                if ($real['answer'] !== $answer['answer'] || self::withoutRequestId($real['error']) !== self::withoutRequestId($answer['error'])) {
                    $wrong[] = $operationId.' | '.$path.' | '.$answer['answer'].' | '.implode(',', $fields).' | real '.$real['answer'];
                }
            }
        }

        $this->assertGreaterThan(50, $asked, 'The ids of the bodies were found.');
        $this->assertSame([], $wrong, 'Each id of none in a body answered neither 422 unknownReference on its field nor as the world\'s own record: operation | field | answer | fields named | real.');
        $this->assertEveryOperationAsked($unasked);
    }

    public function test_a_person_a_body_names_is_answered_alike_whether_out_of_reach_or_none(): void
    {
        $people = $this->bodyPeople();
        [$token, $wrong, $unreached, $asked] = [$this->notReadingPeople(), [], [], 0];
        foreach ($people as [$operationId, $asker, $values, $field]) {
            if ($values === null) {
                if (! isset(self::PERSON_NOT_READ[$operationId])) {
                    $unreached[] = $operationId.' | '.$field.' | the world holds no record for its path';
                }

                continue;
            }
            $asked++;
            $caller = $this->ownRuleCaller($operationId, $field) ?? $token;
            $real = $this->answerAs($this->withValue($asker, $field, $this->worldPerson()), $caller, $values);
            $none = $this->answerAs($this->withValue($asker, $field, self::noRecord('personId')), $caller, $values);
            $named = self::sentPath($field);
            $alike = $real['answer'] === $none['answer'] && self::withoutRequestId($real['error']) === self::withoutRequestId($none['error']);
            // A person the operation checks by its own rule is refused where it takes them, after its own earlier refusals.
            $form = $this->formOf($operationId);
            $ownRule = $form !== null && isset(ResolveInputIds::checkedByOperation($form)[$field]);
            if (($none['answer'] !== '422:unknownReference' || ! array_key_exists($named, (array) ($none['error']['fields'] ?? []))) && ! ($ownRule && $alike)) {
                $unreached[] = $operationId.' | '.$field.' | none '.$none['answer'];
            }
            // A person the operation's own rule lets this caller use, answered success or refused for what the record
            // is, is one they may be told of.
            $usable = $ownRule && ! self::comparable($real, $field);
            if (! $usable && ! $alike) {
                $wrong[] = $operationId.' | '.$field.' | real '.$real['answer'].' | none '.$none['answer'];
            }
        }

        $this->assertGreaterThan(10, $asked, 'The people the bodies name were found.');
        $this->assertSame([], $wrong, 'Each person a body names, out of the caller\'s reach, answered otherwise than an id of none: operation | field | real | none.');
        $this->assertSame([], $unreached, 'Each person a body names whose id of none the step did not answer on its field, so the rule is not proven for it: operation | field | none.');
    }

    public function test_an_id_of_none_is_answered_as_a_real_record_by_every_caller_for_every_action_whatever_else_is_wrong(): void
    {
        $ids = $this->bodyIds();
        $components = (array) ($this->contract()['components']['schemas'] ?? []);
        $callers = $this->everyCallerType();
        $wrong = [];
        $unasked = [];
        $asked = 0;
        foreach ($ids as [$operationId, $asker, $values, $field, $judged]) {
            if ($values === null) {
                $unasked[] = $operationId.': the world holds no record for its path';

                continue;
            }
            $operation = $this->contractOperations()[$operationId] ?? [];
            $person = $this->namesPerson((string) InputIdNames::parameterOf(self::keyOf($field)));
            $real = $this->realAsker($operationId, $asker, $field, $person);
            if ($real === null) {
                $unasked[] = $operationId.': the world holds no record for '.$field;

                continue;
            }
            $none = $this->withValue($real, $field, self::noRecord('personId'));
            foreach (self::variants($operation, $components) as $variant => $set) {
                foreach ($callers as $caller => [$token, $leaveOut, $ownPath]) {
                    $path = $ownPath && $person && in_array(OperationDeclarations::PERSON_PARAMETER, $asker->parameters(), true) ? [...$values, OperationDeclarations::PERSON_PARAMETER => $this->ownId] : $values;
                    $defects = in_array($caller, ['admin', 'notReadingPeople'], true) ? ['' => [], ...self::defects($asker, $operation)] : ['' => []];
                    foreach ($defects as $defect => $without) {
                        // A field the step judges is answered at the step, before a kept answer, so a repeat is judged
                        // again: a record of it the caller reaches may be told from none, which tells them nothing they
                        // may not read, and one they do not reach is answered alike there (the walk of people above).
                        if ($judged && ($caller === 'admin' || ($caller === 'notReadingPeople' && ! $person))) {
                            continue;
                        }
                        $asked++;
                        $this->reauthenticationsGranted($defect !== 'reauthentication');
                        $realAnswer = $this->answerAs(self::withBody($real, $set), $token, $path, null, [...$leaveOut, ...$without]);
                        $noneAnswer = $this->answerAs(self::withBody($none, $set), $token, $path, null, [...$leaveOut, ...$without]);
                        $this->reauthenticationsGranted(true);
                        if (! self::comparable($realAnswer, $field) || ($realAnswer['answer'] === $noneAnswer['answer'] && self::withoutRequestId($realAnswer['error']) === self::withoutRequestId($noneAnswer['error']))) {
                            continue;
                        }
                        $wrong[] = $operationId.' | '.$field.' | '.$caller.($variant === '' ? '' : ' | '.$variant).($defect === '' ? '' : ' | no '.$defect).' | real '.$realAnswer['answer'].' '.self::wordsOf($realAnswer).' | none '.$noneAnswer['answer'].' '.self::wordsOf($noneAnswer);
                    }
                }
            }
        }

        $this->assertGreaterThan(300, $asked, 'The calls by every caller were made.');
        $this->assertSame([], $wrong, 'Each call whose answer for an id of none differs from its answer for a real record refused before it is used: operation | field | caller | action | what is wrong | real | none.');
        $this->assertEveryOperationAsked($unasked);
    }

    /**
     * The token of the caller who holds an operation's own permission and the keys its code asks a second time and
     * nothing else, for a person field the operation checks by its own rule ({@see PersonCheckedByOperation}), whose
     * rule may ask more than reading people; null for any other field, where the path names a person, and where the
     * call sends a tag, which the caller who reads the whole record is given.
     *
     * @param  string  $operationId  The operation.
     * @param  string  $field  The field by its full path, `*` for an item of a list.
     */
    private function ownRuleCaller(string $operationId, string $field): ?string
    {
        $form = $this->formOf($operationId);
        $operation = $this->contractOperations()[$operationId] ?? [];
        if ($form === null || ! isset(ResolveInputIds::checkedByOperation($form)[$field]) || isset($operation['x-namesPerson']) || ($this->operationAskers()[$operationId] ?? null)?->ifMatch === true) {
            return null;
        }
        $givable = array_map(static fn (Permission $permission): string => $permission->value, self::everyPermissionARoleCanBeGranted());

        return $this->holding(array_values(array_intersect(array_unique([(string) ($operation['x-permission'] ?? ''), ...array_map('strval', (array) ($operation['x-alsoAsks'] ?? []))]), $givable)));
    }

    /**
     * Each type of caller the world has, by name, with its token, the headers its calls are made without, and whether
     * a path that names a person names the caller's own record: an admin who holds every permission a role can be
     * given, the caller who holds all of them but reading people, a member with no role, an integration key, a key of
     * each type of hardware, and no credential.
     *
     * @return array<string, array{0: string, 1: list<string>, 2: bool}>
     */
    private function everyCallerType(): array
    {
        $admin = $this->holding(array_map(static fn (Permission $permission): string => $permission->value, self::everyPermissionARoleCanBeGranted()));
        $callers = ['admin' => [$admin, [], false], 'notReadingPeople' => [$this->notReadingPeople(), [], true], 'memberWithNoRole' => [$this->callers()->tokenOf('nobody'), [], false], 'key' => [$this->callers()->tokenOf('key:listTools'), [], false]];
        foreach (self::HARDWARE as $hardware) {
            $callers[$hardware] = [$this->callers()->tokenOf($hardware), [], false];
        }
        $callers['noCredential'] = [$admin, ['Authorization'], false];

        return $callers;
    }

    /**
     * An asker whose body names a real record at a field: the world's own body where it names one there, and
     * otherwise the record the world chooses for everyone of the field's type, beside what a body that names a
     * person also needs; null where the world holds none.
     *
     * @param  string  $operationId  The operation.
     * @param  HolderAsker  $asker  The world's asker.
     * @param  string  $field  The field by its full path, `*` for an item of a list.
     * @param  bool  $person  Whether the field names a person.
     */
    private function realAsker(string $operationId, HolderAsker $asker, string $field, bool $person): ?HolderAsker
    {
        $body = $asker->body ?? [];
        if ($person) {
            foreach (self::BESIDE_A_PERSON[$operationId] ?? [] as $name => $value) {
                if ($value === null) {
                    unset($body[$name]);
                } else {
                    $body[$name] = $value;
                }
            }
        }
        $real = new HolderAsker($asker->name, $asker->operationId, $asker->method, $asker->path, $asker->ifMatch, $asker->type, $asker->what, $body);
        if (self::holdsPath($body, explode('.', str_replace('*', '0', $field)))) {
            return $real;
        }
        $parameter = (string) InputIdNames::parameterOf(self::keyOf($field));
        $id = $person ? $this->worldPerson() : ($this->chosen(new HolderAsker($parameter, $parameter, 'GET', '/{'.$parameter.'}', false, HolderAsker::OPERATION, '', null))[$parameter] ?? null);

        return $id === null ? null : $this->withValue($real, $field, (string) $id);
    }

    /**
     * Each value of an operation's enumerated `action` or `type`, as the fields a body is sent with, by a name for
     * the failure's line; one variant with nothing set where its request has neither.
     *
     * @param  array<string, mixed>  $operation  The operation's entry in the contract.
     * @param  array<array-key, mixed>  $components  The contract's named shapes.
     * @return array<string, array<string, string>>
     */
    private static function variants(array $operation, array $components): array
    {
        $schema = self::followed($operation['requestBody']['content']['application/json']['schema'] ?? null, $components);
        $variants = [];
        foreach (self::ENUMERATED as $name) {
            $property = self::followed($schema['properties'][$name] ?? null, $components);
            foreach ((array) ($property['enum'] ?? []) as $value) {
                $variants[$name.'='.(string) $value] = [$name => (string) $value];
            }
        }

        return $variants === [] ? ['' => []] : $variants;
    }

    /**
     * A schema with its reference to a named shape followed.
     *
     * @param  array<array-key, mixed>|scalar|null  $schema  The schema, decoded; anything else where the contract has none.
     * @param  array<array-key, mixed>  $components  The contract's named shapes.
     * @return array<array-key, mixed>
     */
    private static function followed(array|string|int|float|bool|null $schema, array $components): array
    {
        for ($depth = 0; is_array($schema) && is_string($schema['$ref'] ?? null) && $depth < 5; $depth++) {
            $ref = (string) $schema['$ref'];
            $schema = $components[substr($ref, (int) strrpos($ref, '/') + 1)] ?? null;
        }

        return is_array($schema) ? $schema : [];
    }

    /**
     * An asker with fields of its body set.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  array<string, string>  $set  The fields, by name.
     */
    private static function withBody(HolderAsker $asker, array $set): HolderAsker
    {
        return $set === [] ? $asker : new HolderAsker($asker->name, $asker->operationId, $asker->method, $asker->path, $asker->ifMatch, $asker->type, $asker->what, [...$asker->body ?? [], ...$set]);
    }

    /**
     * Whether the answer to a real record is one an id of none must be answered alike: a refusal given before the
     * record is used, by a step or by the operation's own code for who the caller is or what the call asks, or the
     * record refused as one of none. A success, and a refusal of the state of a record the caller may use, tell of a
     * record the caller may be given, and are not compared; so is a refusal of another code that names the field.
     *
     * @param  array{answer: string, error: array<string, mixed>}  $answer  The answer to the real record.
     * @param  string  $field  The field by its full path, `*` for an item of a list.
     */
    private static function comparable(array $answer, string $field): bool
    {
        $code = (string) ($answer['error']['code'] ?? '');
        $named = array_keys((array) ($answer['error']['fields'] ?? []));
        $here = in_array(self::sentPath($field), $named, true) || in_array(str_replace('*', '0', $field), $named, true) || in_array((string) preg_replace('/\.\*$/', '', $field), $named, true);
        if ($code === RefusalCode::UnknownReference->value) {
            return $here;
        }
        // A refusal of another code that names the field tells what the record is, to a caller who may use it.
        if ($here) {
            return false;
        }

        return in_array($code, array_map(static fn (RefusalCode $refused): string => $refused->value, self::BEFORE_A_RECORD), true);
    }

    /**
     * The words of a refusal, for a failure's line.
     *
     * @param  array{answer: string, error: array<string, mixed>}  $answer  The answer.
     */
    private static function wordsOf(array $answer): string
    {
        return is_string($answer['error']['message'] ?? null) ? '"'.$answer['error']['message'].'"' : '';
    }

    /**
     * Fail every operation a walk could not ask that the table of operations the world cannot call does not name,
     * and every operation the table names that a walk asked.
     *
     * @param  list<string>  $unasked  Each operation not asked, as `operationId: why`.
     */
    private function assertEveryOperationAsked(array $unasked): void
    {
        $left = [];
        foreach ($unasked as $line) {
            if (! isset(self::NOT_CALLED[explode(':', $line)[0]])) {
                $left[] = $line;
            }
        }
        $this->assertSame([], array_values(array_unique($left)), 'Each operation the world could not call, which the table of operations it cannot call does not name.');
    }

    /**
     * Each person a write's body names, found by walking every operation's body in the contract and the one table of
     * names: every field whose name the table resolves to a person, that its request does not leave to its own code,
     * a person the operation checks by its own rule included ({@see PersonCheckedByOperation}). Each with the operation's id,
     * its asker, the path's values, the caller's own record where the path names a person, and the field by its full
     * path, `*` for an item of a list. An operation the world cannot ask fails the test that asks.
     *
     * @return list<array{0: string, 1: HolderAsker, 2: ?array<string, string>, 3: string}>
     */
    private function bodyPeople(): array
    {
        $found = [];
        $ids = $this->bodyIds();
        $this->notReadingPeople();
        foreach ($ids as [$operationId, $asker, $values, $field]) {
            $parameter = InputIdNames::parameterOf(self::keyOf($field));
            $form = $this->formOf($operationId);
            if ($parameter === null || $form === null || ! $this->namesPerson($parameter)) {
                continue;
            }
            if ($values !== null && in_array(OperationDeclarations::PERSON_PARAMETER, $asker->parameters(), true)) {
                $values[OperationDeclarations::PERSON_PARAMETER] = $this->ownId;
            }
            $body = $asker->body ?? [];
            foreach (self::BESIDE_A_PERSON[$operationId] ?? [] as $name => $value) {
                if ($value === null) {
                    unset($body[$name]);
                } else {
                    $body[$name] = $value;
                }
            }
            $found[] = [$operationId, new HolderAsker($asker->name, $asker->operationId, $asker->method, $asker->path, $asker->ifMatch, $asker->type, $asker->what, $body), $values, $field];
        }

        return $found;
    }

    /**
     * Each id a write's body names that the step resolves, found by walking every operation's body in the contract and
     * the one table of names, with the operation's id, its asker, the path's values, the field by its full path and
     * whether the step judges the record as well as finding it.
     *
     * @return list<array{0: string, 1: HolderAsker, 2: ?array<string, string>, 3: string, 4: bool}>
     */
    private function bodyIds(): array
    {
        if ($this->bodyIds !== null) {
            return $this->bodyIds;
        }
        $askers = $this->operationAskers();
        $components = (array) ($this->contract()['components']['schemas'] ?? []);
        $found = [];
        foreach ($this->contractOperations() as $operationId => $operation) {
            if (($operation['_method'] ?? 'GET') === 'GET' || ! isset($askers[$operationId])) {
                continue;
            }
            $form = $this->formOf($operationId);
            $declared = $form === null ? [] : ResolveInputIds::declared($form);
            foreach (BodyIdFields::ofBody($operation, $components) as $field => $key) {
                if (InputIdNames::parameterOf($key) === null || ResolveInputIds::isDeclared($declared, $field)) {
                    continue;
                }
                // An operation the world holds no record for is kept with no values, so a test that must ask it fails.
                $values = $this->chosen($askers[$operationId]);
                $parameter = (string) InputIdNames::parameterOf($key);
                $judged = $form !== null && (isset(ResolveInputIds::judged($form)[$field]) || ($this->namesPerson($parameter) && ! isset(ResolveInputIds::checkedByOperation($form)[$field])));
                $found[] = [$operationId, $askers[$operationId], $values, $field, $judged];
            }
        }

        return $this->bodyIds = $found;
    }

    /**
     * What a call can have wrong besides its ids, each with the headers it is made without: no idempotency key, no
     * tag, no credential, or a reauthentication not given (made without nothing, the verifier saying none counts).
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  array<string, mixed>  $operation  The operation's entry in the contract.
     * @return array<string, list<string>>
     */
    private static function defects(HolderAsker $asker, array $operation): array
    {
        $defects = ['idempotency' => ['Idempotency-Key'], 'credential' => ['Authorization']];
        if ($asker->ifMatch) {
            $defects['tag'] = ['If-Match'];
        }
        if (($operation['x-reauthentication'] ?? 'none') !== 'none') {
            $defects['reauthentication'] = [];
        }

        return $defects;
    }

    /**
     * Whether a path parameter's resolver finds a person.
     *
     * @param  string  $parameter  The parameter.
     */
    private function namesPerson(string $parameter): bool
    {
        $resolvers = $this->app->make(PathRecords::class);

        return $resolvers->has($parameter) && $resolvers->resolverFor($parameter)->resolve($this->worldPerson(), []) instanceof Person;
    }

    /**
     * The token of a fresh caller whose one role holds every permission a role can be given but those that read
     * people, made once; the caller's own id is kept beside it.
     */
    private function notReadingPeople(): string
    {
        if ($this->notReadingPeople === null) {
            $readsPeople = [Permission::MembersPersonView->value, Permission::MembersPersonMineView->value];
            $keys = array_values(array_diff(array_map(static fn (Permission $permission): string => $permission->value, self::everyPermissionARoleCanBeGranted()), $readsPeople));
            [$this->notReadingPeople, $this->ownId] = $this->callers()->holdingWithId($keys);
        }

        return $this->notReadingPeople;
    }

    /**
     * The id of the person the world chooses for everyone, whom a fresh caller does not reach.
     */
    private function worldPerson(): string
    {
        return $this->worldPerson ??= (string) ($this->chosen($this->operationAskers()['readPerson'])['personId'] ?? throw new \LogicException('The world holds no person.'));
    }

    /**
     * The request class an operation's controller takes; null for none.
     *
     * @param  string  $operationId  The operation.
     * @return ?class-string
     */
    private function formOf(string $operationId): ?string
    {
        $operations = $this->app->make(OperationDeclarations::class);
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if ($operations->operationId($route) === $operationId) {
                return ResolveInputIds::formRequestOf($route);
            }
        }

        return null;
    }

    /**
     * An asker whose body names an id at a field: its first item where the field is in a list, and a list of one
     * where the field names a list.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  string  $field  The field by its full path, `*` for an item of a list.
     * @param  string  $id  The id.
     */
    private function withValue(HolderAsker $asker, string $field, string $id): HolderAsker
    {
        $value = InputIdNames::namesList(self::keyOf($field)) ? [$id] : $id;

        return new HolderAsker($asker->name, $asker->operationId, $asker->method, $asker->path, $asker->ifMatch, $asker->type, $asker->what, self::replaced($asker->body ?? [], explode('.', str_replace('*', '0', $field)), $value));
    }

    /**
     * The full path a refusal names for a field: its first item where the field is in a list or names one.
     *
     * @param  string  $field  The field by its full path, `*` for an item of a list.
     */
    private static function sentPath(string $field): string
    {
        $path = str_replace('*', '0', $field);

        return InputIdNames::namesList(self::keyOf($field)) ? $path.'.0' : $path;
    }

    /**
     * Whether a body holds a value at a path, so the world gave it a record of its own.
     *
     * @param  array<mixed>  $body  The body.
     * @param  list<string>  $path  The keys down to the value.
     */
    private static function holdsPath(array $body, array $path): bool
    {
        $key = array_shift($path);
        $key = is_numeric($key) ? (int) $key : (string) $key;
        if (! array_key_exists($key, $body)) {
            return false;
        }

        return $path === [] || (is_array($body[$key]) && self::holdsPath($body[$key], $path));
    }

    /**
     * A field's key, its last name.
     *
     * @param  string  $field  The field by its full path.
     */
    private static function keyOf(string $field): string
    {
        $parts = explode('.', str_replace('.*', '', $field));

        return (string) end($parts);
    }

    /**
     * The fields an operation's request declares in a form the step leaves to the operation's own code.
     *
     * @param  string  $operationId  The operation.
     * @return array<string, true>
     */
    private function declaredOf(string $operationId): array
    {
        $operations = $this->app->make(OperationDeclarations::class);
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if ($operations->operationId($route) === $operationId) {
                $form = ResolveInputIds::formRequestOf($route);

                return $form === null ? [] : ResolveInputIds::declared($form);
            }
        }

        return [];
    }

    /**
     * The world's askers of an operation, by its id.
     *
     * @return array<string, HolderAsker>
     */
    private function operationAskers(): array
    {
        $askers = [];
        foreach ($this->world() as $asker) {
            if ($asker->type === HolderAsker::OPERATION) {
                $askers[$asker->operationId] = $asker;
            }
        }

        return $askers;
    }

    /**
     * The full path of every value of a body that names a record by an id: a key that ends in `Id`, or an item of a
     * list under a key that ends in `Ids`, at any depth, joined by dots.
     *
     * @param  array<mixed>  $body  The body.
     * @param  string  $prefix  The path above it.
     * @return list<string>
     */
    private static function idPaths(array $body, string $prefix = ''): array
    {
        $paths = [];
        foreach ($body as $key => $value) {
            if ($prefix === '' && str_starts_with((string) $key, '_')) {
                continue;
            }
            $path = $prefix.(string) $key;
            if (is_array($value)) {
                if (str_ends_with((string) $key, 'Ids') && $value !== [] && array_is_list($value) && is_string($value[0])) {
                    $paths[] = $path.'.0';
                } else {
                    array_push($paths, ...self::idPaths($value, $path.'.'));
                }
            } elseif (is_string($value) && is_string($key) && str_ends_with($key, 'Id')) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * A body with the value at a path replaced.
     *
     * @param  array<mixed>  $body  The body.
     * @param  list<string>  $path  The keys down to the value.
     * @param  string|list<string>  $value  The value put in its place.
     * @return array<mixed>
     */
    private static function replaced(array $body, array $path, string|array $value): array
    {
        $key = array_shift($path);
        $key = is_numeric($key) ? (int) $key : (string) $key;
        $body[$key] = $path === [] ? $value : self::replaced(is_array($body[$key] ?? null) ? $body[$key] : [], $path, $value);

        return $body;
    }

    /**
     * The token of a fresh person whose one role holds exactly these permissions, made once for each list.
     *
     * @param  list<string>  $keys  The permissions, by key.
     */
    private function holding(array $keys): string
    {
        sort($keys);

        return $this->holders[implode(',', $keys)] ??= $this->callers()->holding($keys);
    }
}
