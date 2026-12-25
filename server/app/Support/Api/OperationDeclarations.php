<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Enums\Contract\RateLimitTargetType;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Controllers\Api\Links\ExchangeSinglePurposeLink;
use App\Http\Controllers\Api\MailingLists\UnsubscribeOneClick;
use App\Http\Controllers\Api\Registrations\SignSignatureRequestAgreement;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\PermissionRoute;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use App\Http\Requests\ApiRequest;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Permissions\PersonReads;
use App\Support\Contract\FieldPresence;
use App\Support\Contract\InputDefault;
use App\Support\Contract\SecretInput;
use App\Support\Files\StoredFileDownload;
use App\Support\Permissions\PermissionDetails;
use App\Support\Permissions\RoutePermission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;

/**
 * Reads what an operation declares from its route (API-1, API-10).
 *
 * An operation is a route in the `api` group whose action is a single-action controller. It declares
 * itself with route middleware, and the middleware that declares is the middleware that enforces: four
 * that every operation carries ({@see CheckPermission}, {@see RateLimit}, {@see CheckReauthentication},
 * {@see CheckScope}) and four it carries when they apply ({@see KeepIdempotency},
 * {@see DeclareRefusals}, {@see SetResponseStatus}, and {@see ChangesCredentials} on an operation that
 * changes how its caller's own person signs in or makes a credential, which no public operation
 * declares), with the permission's marks beside its form ({@see PermissionRoute}). This class is the one
 * reader of those declarations: the steps of the layer, the route walk and the contract generator all
 * read a route through it. Whether an operation is about the person its path names (SEC-10) is read once
 * here, for the step for records and the contract alike. An operation whose answer is one person's
 * record ({@see PersonRecordResource}) that is not given to every caller, and whose path names a person
 * or a record of one person ({@see RecordOfPerson}), as its controller's parameters say, is about that
 * person, and a caller must see what {@see FieldPresence::classesToGive()} says of them to be answered at
 * all: that is read from the return type of its controller, and never marked. An operation whose answer
 * is not one person's record, a list of a person's records or an answer with no body, says so with
 * `addressesPerson` beside its permission's form, with the private classes of that person it needs
 * besides, and a caller must reach the person its path names as the list of people does
 * ({@see PersonReads}). A record of a person that the path names is read by its own permission alone;
 * only a private class the operation needs of its person is asked of it besides. Two more declarations
 * are made where they apply, each a middleware that takes no value (API-10, API-13). First-party only
 * ({@see self::FIRST_PARTY_ONLY}) says that only a first-party frontend's marked key may call the
 * operation. It is held three ways: a route file named `frontend*.php` is loaded under it
 * ({@see self::routeFileMiddleware()}); an operation whose controller is in a `Frontend…` folder, or
 * whose form request declares a secret input ({@see SecretInput}), is a problem without it, but for the
 * public operations that take a link's secret ({@see self::PUBLIC_LINK_SECRETS}); and the tables of the
 * route walk hold it as a fact of each row. Keeping its own transactions
 * ({@see self::KEEPS_OWN_TRANSACTIONS}) says that the layer opens no transaction around the operation's
 * code, which counts a guess outside any transaction and opens its own after the check (SEC-20). It is a
 * problem on an operation that is not first-party, beside a reauthentication and beside an idempotency
 * key, since the layer's one transaction is where a reauthentication is claimed and a first answer kept;
 * and no first-party operation takes an idempotency key (API-4). The two are named here as text: the
 * middleware are the first-party step's own. A file body or a form body ({@see FileBodyRequest},
 * {@see FormBodyRequest}) is never a first-party operation's. A limit also counted by what the call is
 * aimed at ({@see CountTarget}) is a problem on a rate limit class that counts no target, and where it
 * names a field the form request does not declare or a parameter the path does not have. An idempotency
 * key the operation is refused without ({@see RequireIdempotencyKey}) is a problem on an operation that
 * does not keep idempotency, and keeping idempotency ({@see KeepIdempotency}) is a problem on any method
 * but a POST, since a GET, a PUT and a DELETE are safe to repeat by what they are (API-4), and on an
 * operation whose answer may be a stored file ({@see StoredFileDownload}), which is streamed and cannot
 * be kept. A field a limit is counted by is one of one spelling at the top of the input, never a secret,
 * and always has a value ({@see self::fieldTargetProblems()}). A write declares whether it takes its
 * record's version tag in `If-Match` ({@see RequireIfMatch}, API-26): `of` the record one name stands
 * for, or `none` with one of the reasons of {@see NoIfMatch}. Declaring it twice, a value outside those
 * forms, declaring it on a GET, and `of` beside keeping its own transactions, where the layer opens no
 * transaction to hold the record's lock in, are problems. A write that declares neither is no problem
 * here, so the layer still serves it: the route walk holds that every write declares one, and that the
 * name `of` gives has a record's answer registered. The rate limit class takes one second word where it
 * applies: an operation whose ordinary answers may be failures declares that its step counts an answer
 * its code marks as one ({@see RateLimit::countingMarkedResponses()}), and any other second word is a
 * problem. A permission may be declared by a form that names no key ({@see PermissionRoute}): the key is
 * worked out from the route ({@see RoutePermission}), with whom it has built in, and the keys the
 * operation also asks ({@see AlsoAsks}). A form it cannot read, a holder that is neither a relationship
 * of the catalogue nor a {@see BuiltInHolder}, a relationship to a path parameter the path does not have,
 * a key it cannot work out, built in as well beside built in alone, good standing beside built in alone,
 * a holder the path cannot give and a part's record the path does not name above the part are problems,
 * as is a key also asked that is not one ({@see self::listAuthorizationProblems()}).
 */
final readonly class OperationDeclarations
{
    /** The route group every operation is in. */
    public const string GROUP = 'api';

    /** The path parameter that names a person. */
    public const string PERSON_PARAMETER = 'personId';

    /** The namespace an operation's controller is in, under a folder for its tag. */
    public const string CONTROLLER_NAMESPACE = 'App\\Http\\Controllers\\Api\\';

    /** The declaration that only a first-party frontend's marked key may call an operation. */
    public const string FIRST_PARTY_ONLY = 'App\\Http\\Middleware\\FirstPartyOnly';

    /** The declaration that the layer opens no transaction around an operation's code. */
    public const string KEEPS_OWN_TRANSACTIONS = 'App\\Http\\Middleware\\KeepsOwnTransactions';

    /**
     * The public operations that take a link's secret, by controller: the one exception to a secret input
     * being taken by a first-party operation alone, since whoever holds a link's message calls them from
     * any client (SEC-32, API-19). Each declares itself public.
     *
     * @var list<class-string>
     */
    public const array PUBLIC_LINK_SECRETS = [
        ExchangeSinglePurposeLink::class,
        UnsubscribeOneClick::class,
        SignSignatureRequestAgreement::class,
    ];

    /** How a controller's folder begins when every operation in it is first-party only. */
    public const string FIRST_PARTY_FOLDER = 'Frontend';

    /** How the name of a route file begins when every operation in it is first-party only. */
    public const string FIRST_PARTY_ROUTE_FILE = 'frontend';

    /**
     * The rule of a text with one spelling, such as a public id: letters, digits, `_` and `-` alone, of a
     * length, from its start to its end.
     */
    public const string ONE_SPELLING_PATTERN = '#^regex:/(\\^|\\\\A)\\[(A-Z|a-z|0-9|_|-)+\\]\\{[0-9]+(,[0-9]+)?\\}(\\$|\\\\z)/$#';

    /** How a permission's key is written: `area.resource.action`, `area.resource.mine.action`, or two words. */
    public const string KEY_PATTERN = '/^[a-z]+(\.[a-z][A-Za-z0-9]*){1,3}$/';

    /**
     * @param  RoutePermission  $routePermission  Works out the key a form of a route asks.
     */
    public function __construct(private RoutePermission $routePermission) {}

    /**
     * Whether a route is an operation of the API.
     *
     * @param  Route  $route  The route.
     */
    public function isOperation(Route $route): bool
    {
        return in_array(self::GROUP, $this->middlewareOf($route), true);
    }

    /**
     * The middleware a route file of `routes/api/` is loaded under: the `api` group, and for a file whose
     * name begins `frontend` the first-party declaration as well, so that no operation written there can
     * lack it. The application and the route walk both load the folder by this.
     *
     * @param  string  $file  The route file's path.
     * @return list<string>
     */
    public static function routeFileMiddleware(string $file): array
    {
        return str_starts_with(basename($file), self::FIRST_PARTY_ROUTE_FILE) ? [self::GROUP, self::FIRST_PARTY_ONLY] : [self::GROUP];
    }

    /**
     * Whether a route declares itself first-party only, read from its middleware alone, for a step that
     * must not stop at a route that declares itself badly.
     *
     * @param  Route  $route  The route.
     */
    public function declaresFirstParty(Route $route): bool
    {
        foreach ($this->middlewareOf($route) as $middleware) {
            if (explode(':', $middleware, 2)[0] === self::FIRST_PARTY_ONLY) {
                return true;
            }
        }

        return false;
    }

    /**
     * The operation's id: its controller's name in lowerCamelCase.
     *
     * @param  Route  $route  An operation's route.
     * @return ?string Null when the route has no controller class.
     */
    public function operationId(Route $route): ?string
    {
        $controller = $route->getControllerClass();
        if ($controller === null) {
            return null;
        }
        $position = strrpos($controller, '\\');

        return lcfirst($position === false ? $controller : substr($controller, $position + 1));
    }

    /**
     * What an operation declares.
     *
     * @param  Route  $route  An operation's route.
     *
     * @throws \LogicException When the declarations are not whole; the route walk reports each problem.
     */
    public function read(Route $route): OperationDeclaration
    {
        $found = $this->parse($route);
        $problems = $found['problems'];
        if ($problems !== [] || $found['rateLimitClass'] === null || $found['reauthentication'] === null || $found['scopes'] === null || ! $found['permissionDeclared']) {
            throw new \LogicException('The operation at '.$route->uri().' does not declare itself whole: '.implode('; ', $problems ?: ['a declaration is missing']));
        }

        return new OperationDeclaration(
            $this->operationId($route) ?? '',
            (string) $route->getControllerClass(),
            $route->methods()[0],
            $route->uri(),
            $found['permission'],
            $found['rateLimitClass'],
            $found['reauthentication'],
            $found['scopes'],
            $found['takesIdempotencyKey'],
            $this->namesInputRecords($route) && ! in_array(RefusalCode::UnknownReference, $found['refusals'], true) ? [...$found['refusals'], RefusalCode::UnknownReference] : $found['refusals'],
            $found['answerStatus'],
            $found['ownRecordsOnly'],
            $found['namesPathPerson'] || $found['pathPersonClasses'] !== [],
            $found['pathPersonClasses'],
            $found['firstParty'],
            $found['keepsOwnTransactions'],
            $found['rateLimitTarget'],
            $found['requiresIdempotencyKey'],
            $found['asksEachRecord'],
            $found['credentialChange'],
            $found['countsMarkedResponses'],
            $found['ifMatchOf'],
            $found['noIfMatch'],
            $found['permissionKey'],
            $found['permissionForm'],
            $found['builtInFor'],
            $found['builtInForEach'],
            $found['builtInAlone'],
            $found['alsoAsks'],
            $found['grantedInGoodStanding'],
            $found['alsoAsksBuiltIn'],
            $found['builtInForFewer'],
        );
    }

    /**
     * Whether the step that resolves the input's ids can answer an operation `unknownReference`: it takes a body
     * whose fields name a record by a key the one table lists ({@see InputIdNames}), at any depth.
     *
     * @param  Route  $route  The operation's route.
     */
    private function namesInputRecords(Route $route): bool
    {
        $request = $this->formRequestOf((string) $route->getControllerClass());
        if ($request === null || ! is_a($request, ApiRequest::class, true) || in_array($route->methods()[0], ['GET', 'HEAD'], true)) {
            return false;
        }
        foreach (array_keys((new \ReflectionClass($request))->newInstance()->rules()) as $field) {
            $parts = explode('.', (string) preg_replace('/(\.\*)+$/', '', (string) $field));
            if (InputIdNames::parameterOf((string) end($parts)) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Everything wrong with an operation's declarations, its controller's name included: the route walk's
     * findings. None means the operation declares itself whole.
     *
     * @param  Route  $route  An operation's route.
     * @return list<string>
     */
    public function problems(Route $route): array
    {
        $found = $this->parse($route);
        $problems = $found['problems'];
        foreach (['permission' => $found['permissionDeclared'], 'rate limit class' => $found['rateLimitClass'] !== null,
            'reauthentication' => $found['reauthentication'] !== null, 'scopes' => $found['scopes'] !== null] as $what => $declared) {
            if (! $declared) {
                $problems[] = "declares no {$what}";
            }
        }

        return [...$problems, ...$this->controllerProblems($route)];
    }

    /**
     * Read the declarations from the route's middleware, keeping every problem met.
     *
     * @param  Route  $route  The route.
     * @return array{problems: list<string>, permissionDeclared: bool, permission: ?Permission, ownRecordsOnly: bool, namesPathPerson: bool, pathPersonClasses: list<VisibilityClass>, rateLimitClass: ?RateLimitClass, reauthentication: ?Reauthentication, scopes: ?list<TokenScope>, takesIdempotencyKey: bool, refusals: list<RefusalCode>, answerStatus: ?int, firstParty: bool, keepsOwnTransactions: bool, rateLimitTarget: ?CountedTarget, requiresIdempotencyKey: bool, asksEachRecord: bool, credentialChange: ?CredentialChange, countsMarkedResponses: bool, ifMatchOf: ?string, noIfMatch: ?NoIfMatch, permissionKey: ?string, permissionForm: ?string, builtInFor: list<string>, builtInForEach: array<string, string>, builtInAlone: bool, alsoAsks: list<string>, grantedInGoodStanding: bool, alsoAsksBuiltIn: array<string, list<string>>, builtInForFewer: bool}
     */
    private function parse(Route $route): array
    {
        $found = ['problems' => [], 'permissionDeclared' => false, 'permission' => null, 'ownRecordsOnly' => false, 'asksEachRecord' => false, 'namesPathPerson' => false, 'pathPersonClasses' => [], 'rateLimitClass' => null, 'reauthentication' => null,
            'scopes' => null, 'takesIdempotencyKey' => false, 'refusals' => [], 'answerStatus' => null, 'firstParty' => false, 'keepsOwnTransactions' => false, 'rateLimitTarget' => null, 'requiresIdempotencyKey' => false, 'credentialChange' => null, 'countsMarkedResponses' => false, 'ifMatchOf' => null, 'noIfMatch' => null,
            'permissionKey' => null, 'permissionForm' => null, 'builtInFor' => [], 'builtInForEach' => [], 'builtInAlone' => false, 'alsoAsks' => [], 'grantedInGoodStanding' => false, 'builtInForFewer' => false, 'alsoAsksBuiltIn' => []];
        $namedClasses = [];
        $seen = [];
        foreach ($this->middlewareOf($route) as $middleware) {
            [$name, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');
            $values = $parameters === '' ? [] : explode(',', $parameters);
            if (! in_array($name, [CheckPermission::class, RateLimit::class, CheckReauthentication::class, CheckScope::class,
                KeepIdempotency::class, DeclareRefusals::class, SetResponseStatus::class, self::FIRST_PARTY_ONLY, self::KEEPS_OWN_TRANSACTIONS,
                CountTarget::class, RequireIdempotencyKey::class, ChangesCredentials::class, RequireIfMatch::class, AlsoAsks::class], true)) {
                continue;
            }
            if (isset($seen[$name])) {
                $found['problems'][] = 'declares '.class_basename($name).' twice';

                continue;
            }
            $seen[$name] = true;
            match ($name) {
                CheckPermission::class => [$found['permissionDeclared'], $found['permission'], $found['ownRecordsOnly'], $found['namesPathPerson'], $found['asksEachRecord'], $namedClasses, $found['permissionKey'], $found['permissionForm'], $found['builtInFor'], $found['builtInForEach'], $found['builtInAlone'], $found['grantedInGoodStanding'], $found['builtInForFewer']] = in_array($values[0] ?? '', PermissionRoute::FORMS, true)
                    ? $this->readForm($route, $values, $found['problems'])
                    : [...$this->readPermission($values, $found['problems']), null, [], [], false, false, false],
                AlsoAsks::class => [$found['alsoAsks'], $found['alsoAsksBuiltIn']] = $this->alsoAsks($values, $found['problems']),
                RateLimit::class => [$found['rateLimitClass'], $found['countsMarkedResponses']] = $this->rateLimit($values, $found['problems']),
                CheckReauthentication::class => $found['reauthentication'] = $this->one(Reauthentication::class, $values, 'reauthentication', $found['problems']),
                CheckScope::class => $found['scopes'] = $this->many(TokenScope::class, $values, 'scope', $found['problems']),
                KeepIdempotency::class => $found['takesIdempotencyKey'] = $this->none($name, $values, $found['problems']),
                self::FIRST_PARTY_ONLY => $found['firstParty'] = $this->none($name, $values, $found['problems']),
                self::KEEPS_OWN_TRANSACTIONS => $found['keepsOwnTransactions'] = $this->none($name, $values, $found['problems']),
                DeclareRefusals::class => $found['refusals'] = $this->many(RefusalCode::class, $values, 'refusal code', $found['problems']),
                SetResponseStatus::class => $found['answerStatus'] = $this->status($values, $found['problems']),
                CountTarget::class => $found['rateLimitTarget'] = $this->target($values, $found['problems']),
                RequireIdempotencyKey::class => $found['requiresIdempotencyKey'] = $this->none($name, $values, $found['problems']),
                ChangesCredentials::class => $found['credentialChange'] = $this->one(CredentialChange::class, $values, 'credential change', $found['problems']),
                RequireIfMatch::class => [$found['ifMatchOf'], $found['noIfMatch']] = $this->ifMatch($values, $found['problems']),
            };
        }
        // Laravel drops at run time whatever withoutMiddleware() names, so a step listed above may not run.
        foreach ($route->excludedMiddleware() as $excluded) {
            $found['problems'][] = 'takes the step '.(is_string($excluded) ? $excluded : get_debug_type($excluded)).' off its route, where no operation leaves out a step of the layer';
        }
        // One whose own code asks each record, and whose path names a person, is about that person: the
        // step for records asks of the person only that the caller reaches them, as reading a person asks (PRM-5, PRM-15).
        if ($found['asksEachRecord'] && in_array(self::PERSON_PARAMETER, $route->parameterNames(), true)) {
            $found['namesPathPerson'] = true;
        }
        $answered = $route->parameterNames() === [] ? [] : $this->personRecordsAnswered($route);
        if ($found['namesPathPerson'] && ! in_array(self::PERSON_PARAMETER, $route->parameterNames(), true) && ! $this->givenPathPerson($route)) {
            $found['problems'][] = 'declares that it names the person its path names, and its path names no '.self::PERSON_PARAMETER.' and no record of one person';
        }
        $derived = [];
        foreach ($answered as $class) {
            foreach (FieldPresence::classesToGive($class) as $needed) {
                $derived[$needed->value] = $needed;
            }
        }
        if ($found['namesPathPerson'] && $namedClasses !== [] && $derived !== []) {
            $found['problems'][] = 'declares that it names the person its path names, which its answer, one person\'s record, says already';
        }
        // One that answers a person's record and is given its path's person addresses that person, whatever classes it asks.
        $found['namesPathPerson'] = $found['namesPathPerson'] || ($answered !== [] && in_array(self::PERSON_PARAMETER, $route->parameterNames(), true));
        $found['pathPersonClasses'] = $namedClasses !== [] ? $namedClasses : array_values($derived);
        $public = $found['permissionDeclared'] && $found['permissionKey'] === null;
        if ($found['permissionDeclared'] && $found['scopes'] !== null && $public !== ($found['scopes'] === [])) {
            $found['problems'][] = 'a public operation lists no scope, and every other lists at least one';
        }
        $found['problems'] = [...$found['problems'], ...$this->firstPartyProblems($route, $found['firstParty'], $found['keepsOwnTransactions'], $found['reauthentication'], $found['takesIdempotencyKey'], $public)];
        if ($found['credentialChange'] !== null && $public) {
            $found['problems'][] = 'declares '.class_basename(ChangesCredentials::class).', and is public, which no credential is needed for';
        }
        if ($found['requiresIdempotencyKey'] && ! $found['takesIdempotencyKey']) {
            $found['problems'][] = 'declares '.class_basename(RequireIdempotencyKey::class).', and does not keep idempotency: it declares '.class_basename(KeepIdempotency::class).' beside it';
        }
        if ($found['rateLimitTarget'] !== null) {
            $found['problems'] = [...$found['problems'], ...$this->targetProblems($route, $found['rateLimitTarget'], $found['rateLimitClass'])];
        }
        if (isset($seen[RequireIfMatch::class]) && in_array('GET', $route->methods(), true)) {
            $found['problems'][] = 'declares '.class_basename(RequireIfMatch::class).' on a GET, which changes nothing';
        }
        if ($found['ifMatchOf'] !== null && $found['keepsOwnTransactions']) {
            $found['problems'][] = 'declares '.class_basename(RequireIfMatch::class).' of '.$found['ifMatchOf'].' beside KeepsOwnTransactions, and the tag is compared under the record\'s lock in the layer\'s one transaction';
        }
        if ($found['takesIdempotencyKey'] && ! in_array('POST', $route->methods(), true)) {
            $found['problems'][] = 'declares '.class_basename(KeepIdempotency::class).' on a '.$route->methods()[0].', which is safe to repeat by what it is: only a POST takes an idempotency key';
        }
        if ($found['takesIdempotencyKey'] && $this->respondsWithFile($route)) {
            $found['problems'][] = 'declares '.class_basename(KeepIdempotency::class).', and its answer may be a stored file, whose bytes are streamed and cannot be kept to answer a repeat';
        }

        return $found;
    }

    /**
     * The declaration of whether a write takes its record's version tag: `of` and the name of the record, or
     * `none` and its reason.
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     * @return array{0: ?string, 1: ?NoIfMatch} The name it is of, and the reason none is taken; both null
     *                                          where the declaration is not in either form.
     *
     * @param-out list<string> $problems
     */
    private function ifMatch(array $values, array &$problems): array
    {
        $form = $values[0] ?? '';
        $value = $values[1] ?? '';
        if (count($values) === 2 && $form === RequireIfMatch::OF && preg_match('/^[a-z][A-Za-z0-9]*$/', $value) === 1) {
            return [$value, null];
        }
        $reason = count($values) === 2 && $form === RequireIfMatch::NONE ? NoIfMatch::tryFrom($value) : null;
        if ($reason !== null) {
            return [null, $reason];
        }
        $problems[] = 'declares '.class_basename(RequireIfMatch::class).' as '.implode(',', $values).', where it takes of and a name, or none and a reason of '.implode(', ', array_map(static fn (NoIfMatch $case): string => $case->value, NoIfMatch::cases()));

        return [null, null];
    }

    /**
     * The declaration of what a limit is also counted by: a type, and the field or the path's parameter
     * for any type but the caller; for the caller, the setting it is counted by, where it names one.
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     *
     * @param-out list<string> $problems
     */
    private function target(array $values, array &$problems): ?CountedTarget
    {
        $type = RateLimitTargetType::tryFrom($values[0] ?? '');
        $name = $values[1] ?? null;
        if ($type === null || count($values) > 2 || ($type !== RateLimitTargetType::Caller && $name === null) || $name === '') {
            $problems[] = 'declares a target to count that is not a field, a path\'s parameter or the caller: '.implode(',', $values);

            return null;
        }

        return new CountedTarget($type, $name);
    }

    /**
     * Where a limit counted by target breaks the rules: on a class that counts no target, whose limit would
     * pass it over in silence (SEC-7); naming a field the form request does not declare at the top of
     * its input; naming a parameter the path does not have.
     *
     * @param  Route  $route  The route.
     * @param  CountedTarget  $target  What it is counted by.
     * @param  ?RateLimitClass  $class  The operation's rate limit class; null where it declares none.
     * @return list<string>
     */
    private function targetProblems(Route $route, CountedTarget $target, ?RateLimitClass $class): array
    {
        $problems = [];
        if ($class !== null && ! in_array(CountedBy::Target, $class->countedBy(), true)) {
            $problems[] = "declares a target to count, {$target->text()}, and its rate limit class {$class->value} counts none";
        }
        if ($target->type === RateLimitTargetType::PathRecord && ! in_array($target->name, $route->parameterNames(), true)) {
            $problems[] = "counts its limit by the path's parameter {$target->name}, which its path does not have";
        }
        if ($target->type === RateLimitTargetType::Field || $target->type === RateLimitTargetType::TypedAddress) {
            $problems = [...$problems, ...$this->fieldTargetProblems($route, $target)];
        }

        return $problems;
    }

    /**
     * Where a limit counted by a field breaks the rules (SEC-7, LOG-3): a field the form request does
     * not declare, or not at the top of its input, which the step for the target does not read; a secret
     * input, which is never counted by its value; one that may be left out with no value declared for it
     * ({@see InputDefault}), or sent as null, so every caller who leaves it out would share one count; and
     * for a field counted by its value, one whose rules let one value be sent in two spellings, which would
     * be counted apart: it is a public id (text of letters and digits alone, of a length), a list of
     * values or a strict whole number. A typed address is text, and is counted in the one form an address
     * is counted by.
     *
     * @param  Route  $route  The route.
     * @param  CountedTarget  $target  The field it is counted by.
     * @return list<string>
     */
    private function fieldTargetProblems(Route $route, CountedTarget $target): array
    {
        $field = (string) $target->name;
        if (str_contains($field, '.')) {
            return ["counts its limit by the field {$field}, which is not at the top of its input"];
        }
        $request = $this->formRequestOf((string) $route->getControllerClass());
        $rules = $request === null || ! is_a($request, ApiRequest::class, true) ? [] : (new \ReflectionClass($request))->newInstance()->rules();
        if ($request === null || ! array_key_exists($field, $rules)) {
            return ["counts its limit by the field {$field}, which its form request does not declare"];
        }
        $problems = [];
        foreach ((new \ReflectionClass($request))->getAttributes(SecretInput::class) as $attribute) {
            if ($attribute->newInstance()->field === $field) {
                $problems[] = "counts its limit by the field {$field}, which is a secret input and is never counted by its value";
            }
        }
        $fieldRules = is_string($rules[$field]) ? explode('|', $rules[$field]) : (is_array($rules[$field]) ? $rules[$field] : [$rules[$field]]);
        $named = array_values(array_filter($fieldRules, 'is_string'));
        $defaulted = false;
        foreach ((new \ReflectionClass($request))->getAttributes(InputDefault::class) as $attribute) {
            $defaulted = $defaulted || $attribute->newInstance()->field === $field;
        }
        if (array_intersect(['required', 'present'], $named) === [] && ! $defaulted) {
            $problems[] = "counts its limit by the field {$field}, which may be left out and declares no value it is then taken to be";
        }
        if (in_array('nullable', $named, true)) {
            $problems[] = "counts its limit by the field {$field}, which may be sent as null";
        }
        if ($target->type === RateLimitTargetType::TypedAddress) {
            if (! in_array('string', $named, true)) {
                $problems[] = "counts its limit by the address in the field {$field}, which is not text";
            }

            return $problems;
        }
        $text = in_array('string', $named, true);
        $publicId = $text && array_filter($named, static fn (string $rule): bool => preg_match(self::ONE_SPELLING_PATTERN, $rule) === 1) !== [];
        $listed = $text && (array_filter($named, static fn (string $rule): bool => str_starts_with($rule, 'in:')) !== []
            || array_filter($fieldRules, static fn (mixed $rule): bool => $rule instanceof In || $rule instanceof Enum) !== []);
        if (! $publicId && ! $listed && ! in_array('integer:strict', $named, true)) {
            $problems[] = "counts its limit by the field {$field}, whose rules let one value be sent in more than one spelling: a field a limit is counted by is a public id, a list of values or integer:strict";
        }

        return $problems;
    }

    /**
     * Whether a controller's `__invoke` may answer with a stored file ({@see StoredFileDownload}), read
     * from its return type.
     *
     * @param  Route  $route  The route.
     */
    private function respondsWithFile(Route $route): bool
    {
        $controller = (string) $route->getControllerClass();
        if (! class_exists($controller) || ! method_exists($controller, '__invoke')) {
            return false;
        }
        $type = (new \ReflectionMethod($controller, '__invoke'))->getReturnType();
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $one) {
            if ($one instanceof \ReflectionNamedType && ! $one->isBuiltin() && is_a($one->getName(), StoredFileDownload::class, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The form request a controller's `__invoke` takes, if any.
     *
     * @param  string  $controller  The controller's class; one that is not a class takes none.
     * @return ?class-string<FormRequest>
     */
    public function formRequestOf(string $controller): ?string
    {
        if (! class_exists($controller) || ! method_exists($controller, '__invoke')) {
            return null;
        }
        foreach ((new \ReflectionMethod($controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && is_a($type->getName(), FormRequest::class, true)) {
                /** @var class-string<FormRequest> */
                return $type->getName();
            }
        }

        return null;
    }

    /**
     * Where a route breaks the rules of the two declarations made where they apply: an operation of a
     * `Frontend…` folder, or one whose form request declares a secret input, that is not first-party only,
     * but for a public operation that takes a link's secret ({@see self::PUBLIC_LINK_SECRETS});
     * one that keeps its own transactions and is not first-party, asks a reauthentication or takes an
     * idempotency key; and a first-party operation that takes an idempotency key.
     *
     * @param  Route  $route  The route.
     * @param  bool  $firstParty  Whether it declares itself first-party only.
     * @param  bool  $ownTransactions  Whether it declares that it keeps its own transactions.
     * @param  ?Reauthentication  $reauthentication  The reauthentication it declares; null where it declares none.
     * @param  bool  $idempotencyKey  Whether it takes an idempotency key.
     * @param  bool  $public  Whether it declares itself public.
     * @return list<string>
     */
    private function firstPartyProblems(Route $route, bool $firstParty, bool $ownTransactions, ?Reauthentication $reauthentication, bool $idempotencyKey, bool $public): array
    {
        $problems = [];
        $firstPartyOnly = class_basename(self::FIRST_PARTY_ONLY);
        $ownName = class_basename(self::KEEPS_OWN_TRANSACTIONS);
        $controller = (string) $route->getControllerClass();
        $segments = explode('\\', $controller);
        $folder = count($segments) > 1 ? $segments[count($segments) - 2] : '';
        if (! $firstParty && str_starts_with($folder, self::FIRST_PARTY_FOLDER)) {
            $problems[] = "its controller is in the folder {$folder}, whose operations are first-party only, and it does not declare {$firstPartyOnly}";
        }
        $linkSecret = in_array($controller, self::PUBLIC_LINK_SECRETS, true);
        if ($linkSecret && ! $public) {
            $problems[] = 'is listed among the public operations that take a link\'s secret, and it does not declare itself public';
        }
        if (! $firstParty && ! ($linkSecret && $public)) {
            foreach ($this->secretInputs($controller) as $request => $fields) {
                $problems[] = 'its form request '.class_basename($request).' declares the secret input '.implode(', ', $fields).", which only a first-party operation takes, and it does not declare {$firstPartyOnly}";
            }
        }
        if ($ownTransactions && ! $firstParty) {
            $problems[] = "declares {$ownName}, which only a first-party operation may, and it does not declare {$firstPartyOnly}";
        }
        if ($ownTransactions && $reauthentication !== null && $reauthentication !== Reauthentication::None) {
            $problems[] = "declares {$ownName} beside the reauthentication {$reauthentication->value}, which is claimed in the layer's one transaction";
        }
        if ($ownTransactions && $idempotencyKey) {
            $problems[] = "declares {$ownName} beside KeepIdempotency, whose first answer is kept in the layer's one transaction";
        }
        if ($firstParty && $idempotencyKey) {
            $problems[] = "declares {$firstPartyOnly} beside KeepIdempotency, and no first-party operation takes an idempotency key";
        }
        $request = $this->formRequestOf($controller);
        if ($firstParty && $request !== null && (is_a($request, FileBodyRequest::class, true) || is_a($request, FormBodyRequest::class, true))) {
            $problems[] = "declares {$firstPartyOnly}, and its form request ".class_basename($request).' takes a file or a form as its body, which no first-party operation takes';
        }

        return $problems;
    }

    /**
     * The secret inputs the form request of a controller's `__invoke` declares, by the request's class.
     *
     * @param  string  $controller  The controller's class; one that is not a class has none.
     * @return array<class-string<FormRequest>, non-empty-list<string>>
     */
    private function secretInputs(string $controller): array
    {
        if (! class_exists($controller) || ! method_exists($controller, '__invoke')) {
            return [];
        }
        $secrets = [];
        foreach ((new \ReflectionMethod($controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof \ReflectionNamedType || $type->isBuiltin() || ! is_a($type->getName(), FormRequest::class, true)) {
                continue;
            }
            /** @var class-string<FormRequest> $request */
            $request = $type->getName();
            $fields = array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->field, (new \ReflectionClass($request))->getAttributes(SecretInput::class));
            if ($fields !== []) {
                $secrets[$request] = $fields;
            }
        }

        return $secrets;
    }

    /**
     * Whether the operation's controller is given a person, a record of one person ({@see RecordOfPerson}) or a
     * household, whose answer names its people, for a parameter of its path.
     *
     * @param  Route  $route  The route.
     */
    private function givenPathPerson(Route $route): bool
    {
        $controller = $route->getControllerClass();
        if ($controller === null || ! method_exists($controller, '__invoke')) {
            return false;
        }
        foreach ((new \ReflectionMethod($controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (in_array($parameter->getName(), $route->parameterNames(), true) && $type instanceof \ReflectionNamedType
                && (is_a($type->getName(), Person::class, true) || is_a($type->getName(), RecordOfPerson::class, true) || is_a($type->getName(), Household::class, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The classes of one person's record that the operation's controller answers with, beside a refusal,
     * read from the return type of `__invoke`, where the controller is given a person, a record of one
     * person ({@see RecordOfPerson}) or a household for a parameter of its path; none for any other.
     *
     * @param  Route  $route  The route.
     * @return list<class-string<PersonRecordResource>>
     */
    private function personRecordsAnswered(Route $route): array
    {
        $controller = $route->getControllerClass();
        if ($controller === null || ! $this->givenPathPerson($route)) {
            return [];
        }
        $type = (new \ReflectionMethod($controller, '__invoke'))->getReturnType();
        $records = [];
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $one) {
            if ($one instanceof \ReflectionNamedType && ! $one->isBuiltin() && is_a($one->getName(), PersonRecordResource::class, true)) {
                $records[] = $one->getName();
            }
        }

        return $records;
    }

    /**
     * The permission declaration that is no form of the rule: `public` alone. Anything else is a problem, since a
     * route names no key (API-10).
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     * @return array{0: bool, 1: ?Permission, 2: bool, 3: bool, 4: bool, 5: list<VisibilityClass>, 6: ?string} Whether
     *                                                                                                         it is declared, then as {@see self::readForm()}: nothing of a key, for a public operation.
     *
     * @param-out list<string> $problems
     */
    private function readPermission(array $values, array &$problems): array
    {
        if ($values !== [CheckPermission::PUBLIC]) {
            $problems[] = 'declares its permission in no form of the rule: '.implode(',', $values);

            return [false, null, false, false, false, [], null];
        }

        return [true, null, false, false, false, [], null];
    }

    /**
     * A permission declared by a form that names no key ({@see PermissionRoute}): the key worked out from the
     * route, which may be no case of the catalogue, with whom it has built in and today's marks beside it.
     *
     * @param  Route  $route  The route.
     * @param  list<string>  $values  The middleware's parameters: the form's word, then its parts.
     * @param  list<string>  $problems  The problems met so far.
     * @return array{0: bool, 1: ?Permission, 2: bool, 3: bool, 4: bool, 5: list<VisibilityClass>, 6: ?string, 7: ?string, 8: list<string>, 9: array<string, string>, 10: bool, 11: bool, 12: bool}
     *                                                                                                                                                                                              As {@see self::readPermission()}, then the form's word, whom it has built in,
     *                                                                                                                                                                                              the relationship to each path parameter's record, whether its built-in holders are the only ones, and whether good
     *                                                                                                                                                                                              standing gives its every-record key.
     *
     * @param-out list<string> $problems
     */
    private function readForm(Route $route, array $values, array &$problems): array
    {
        try {
            $form = PermissionRoute::parse($values);
        } catch (\InvalidArgumentException $failure) {
            $problems[] = 'declares its permission in a form it cannot read: '.$failure->getMessage();

            return [false, null, false, false, false, [], null, null, [], [], false, false, false];
        }
        foreach ($form->builtInFor() as $holder) {
            if (Relationship::tryFrom($holder) === null && BuiltInHolder::tryFrom($holder) === null) {
                $problems[] = "builds its permission in for '{$holder}', which is no relationship of the catalogue and no other holder";
            }
        }
        foreach ($form->builtInForEach() as $parameter => $relationship) {
            if (Relationship::tryFrom($relationship) === null) {
                $problems[] = "builds its permission in for the relationship '{$relationship}', which is not in the catalogue";
            }
            if (! in_array((string) $parameter, $route->parameterNames(), true)) {
                $problems[] = "builds its permission in for each record of the parameter {$parameter}, which its path does not have";
            }
        }
        if (($form->has(PermissionRoute::ALSO_FOR) || $form->has(PermissionRoute::ALSO_FOR_EACH)) && $form->isBuiltInAlone()) {
            $problems[] = 'builds its permission in as well and alone at once: it declares alsoFor beside onlyFor';
        }
        if ($form->grantedInGoodStanding() && $form->isBuiltInAlone()) {
            $problems[] = 'declares inGoodStanding beside onlyFor, which asks nothing a role is given: built in alone, good standing is named among onlyFor';
        }
        $problems = [...$problems, ...self::listAuthorizationProblems($route, $form, fn (string $uri): array => $this->routePermission->resourcesNamedAt($uri))];
        $classes = $form->has(PermissionRoute::ADDRESSES_PERSON) ? $this->many(VisibilityClass::class, array_values(array_diff($form->part(PermissionRoute::ADDRESSES_PERSON), [PermissionRoute::MARKED])), 'visibility class', $problems) : [];
        try {
            $key = $this->routePermission->keyOf($route->methods()[0], $route->uri(), (string) $route->getControllerClass(), $form);
        } catch (\LogicException $failure) {
            $problems[] = 'declares a permission whose key cannot be worked out: '.$failure->getMessage();

            return [false, null, false, false, false, [], null, null, [], [], false, false, false];
        }
        $permission = Permission::tryFrom($key);
        $eachRecord = $form->has(PermissionRoute::EACH_RECORD);
        if ($eachRecord && $permission !== null && $permission->mayBeLimitedTo() === []) {
            $problems[] = "declares that its own code asks each record of {$permission->value}, which no holding may be limited for";
        }

        return [true, $permission, $form->has(PermissionRoute::OWN_RECORDS), $form->has(PermissionRoute::ADDRESSES_PERSON), $eachRecord, $classes, $key, $form->form, $form->builtInFor(), $form->builtInForEach(), $form->isBuiltInAlone(), $form->grantedInGoodStanding(), $form->has(PermissionRoute::FEWER_FOR)];
    }

    /**
     * What a form builds in, or names as its record, that its path cannot give (PRM-15). A
     * relationship is to a record, so on a path that names no record it reaches nothing, unless the operation's
     * own code asks each record (`eachRecord`), or, for a relationship of
     * {@see PermissionRoute::OWN_RECORD_RELATIONSHIPS}, it acts on the caller's own records alone (`ownRecords`),
     * where the person themselves is the caller. Any signed-in person has the operation built in only where the
     * path names no record, or the operation acts on the caller's own records alone: anywhere else it would give
     * every signed-in person another's records. A part of a record names the record of the path above its own
     * part: a word of the path, in the singular, that an id or `current` follows before the part's own word, or a
     * resource the facts declare a part of a word of the path above ({@see PermissionDetails::PARTS}), or the name
     * a route at that record's own address gives it by `resource:`. A part's path ends on its own word, or on its
     * own id after it.
     *
     * @param  Route  $route  The route.
     * @param  PermissionRoute  $form  Its form.
     * @param  \Closure(string): list<string>  $namedAt  The resources the routes at an address name by `resource:`.
     * @return list<string>
     */
    private static function listAuthorizationProblems(Route $route, PermissionRoute $form, \Closure $namedAt): array
    {
        $problems = [];
        $namesRecord = $route->parameterNames() !== [];
        $eachRecord = $form->has(PermissionRoute::EACH_RECORD);
        $ownRecords = $form->has(PermissionRoute::OWN_RECORDS);
        $ownRelationships = array_map(static fn (Relationship $relationship): string => $relationship->value, PermissionRoute::OWN_RECORD_RELATIONSHIPS);
        foreach ($form->builtInFor() as $holder) {
            $relationship = Relationship::tryFrom($holder);
            if ($relationship !== null && ! $namesRecord && ! $eachRecord && ! ($ownRecords && in_array($holder, $ownRelationships, true))) {
                $problems[] = "builds its permission in for the relationship {$holder}, and its path names no record for it to reach: only eachRecord allows it, or ownRecords for ".implode(', ', $ownRelationships);
            }
            if ($holder === BuiltInHolder::SignedIn->value && $namesRecord && ! $ownRecords) {
                $problems[] = 'builds its permission in for any signed-in person, and its path names a record: only an operation on the caller\'s own records alone (ownRecords) may';
            }
        }
        if ($form->form === PermissionRoute::PART_OF) {
            $record = $form->part(PermissionRoute::RECORD)[0] ?? '';
            $segments = RoutePermission::segments($route->uri());
            // A part's path ends on its own word, or on its own id after it.
            $last = $segments === [] ? '' : $segments[count($segments) - 1];
            $own = str_starts_with($last, '{') || $last === 'current' ? count($segments) - 2 : count($segments) - 1;
            $above = [];
            $wordsAbove = [];
            $named = [];
            for ($at = 0; $at < $own; $at++) {
                $word = $segments[$at];
                if (str_starts_with($word, '{') || $word === 'current') {
                    continue;
                }
                $wordsAbove[] = RoutePermission::singular($word);
                $next = $segments[$at + 1] ?? '';
                if ($at + 1 < $own && (str_starts_with($next, '{') || $next === 'current')) {
                    $above[] = RoutePermission::singular($word);
                    // The name a route at the record's own address gives it, where that is not the path's word.
                    $named = [...$named, ...$namedAt(implode('/', array_slice($segments, 0, $at + 2)))];
                }
            }
            // The record is (a) a word of the path above, (b) a resource the facts declare a part of such a word, or
            // (c) the name a route at the record's own address gives it by `resource:`.
            $partOf = PermissionDetails::PARTS[$record] ?? null;
            $allowed = in_array($record, $above, true) || ($partOf !== null && in_array($partOf, $wordsAbove, true)) || in_array($record, $named, true);
            if ($own < 1 || ! $allowed) {
                $problems[] = "declares itself a part of the record {$record}, which is no record its path names above its own part";
            }
        }

        return $problems;
    }

    /**
     * The keys an operation also asks: each a key, each once; and for a mine key that no path names, whom it is
     * built in for, written after it as `key=holder+holder` ({@see AlsoAsks::builtIn()}).
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     * @return array{0: list<string>, 1: array<string, list<string>>} The keys, and the holders of each built in.
     *
     * @param-out list<string> $problems
     */
    private function alsoAsks(array $values, array &$problems): array
    {
        $keys = [];
        $builtIn = [];
        foreach ($values as $value) {
            $parts = explode('=', $value, 2);
            $key = $parts[0];
            $holders = $parts[1] ?? null;
            if (preg_match(self::KEY_PATTERN, $key) !== 1) {
                $problems[] = "declares that it also asks '{$key}', which is not a permission's key";
            } elseif (in_array($key, $keys, true)) {
                $problems[] = "declares that it also asks {$key} twice";
            } else {
                $keys[] = $key;
            }
            if ($holders === null) {
                continue;
            }
            $named = explode('+', $holders);
            foreach ($named as $holder) {
                if (Relationship::tryFrom($holder) === null && BuiltInHolder::tryFrom($holder) === null) {
                    $problems[] = "declares that it also asks {$key} built in for '{$holder}', which is no relationship of the catalogue and no other holder";
                }
            }
            if (! RoutePermission::isMineKey($key)) {
                $problems[] = "declares that it also asks {$key} built in, which is no mine key";
            }
            sort($named, SORT_STRING);
            $builtIn[$key] = $named;
        }
        if ($values === []) {
            $problems[] = 'declares that it also asks permissions, and names none';
        }

        return [$keys, $builtIn];
    }

    /**
     * Exactly one value of a catalogue.
     *
     * @template TCase of \BackedEnum
     *
     * @param  class-string<TCase>  $catalogue  The enum.
     * @param  list<string>  $values  The middleware's parameters.
     * @param  string  $what  What the value is, for a problem.
     * @param  list<string>  $problems  The problems met so far.
     * @return ?TCase
     *
     * @param-out list<string> $problems
     */
    private function one(string $catalogue, array $values, string $what, array &$problems): ?\BackedEnum
    {
        if (count($values) !== 1) {
            $problems[] = "declares {$what} with ".count($values).' values, where it takes one';

            return null;
        }

        return $this->many($catalogue, $values, $what, $problems)[0] ?? null;
    }

    /**
     * The rate limit class, and whether its step also counts marked answers: the class's value alone, or
     * with the one second word {@see RateLimit::COUNTS_MARKED_RESPONSES}. Any other second word is a problem.
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     * @return array{0: ?RateLimitClass, 1: bool}
     *
     * @param-out list<string> $problems
     */
    private function rateLimit(array $values, array &$problems): array
    {
        if (count($values) === 2 && $values[1] !== RateLimit::COUNTS_MARKED_RESPONSES) {
            $problems[] = "declares its rate limit class with the word '{$values[1]}', where it takes only ".RateLimit::COUNTS_MARKED_RESPONSES;

            return [null, false];
        }
        $countsMarked = count($values) === 2;

        return [$this->one(RateLimitClass::class, $countsMarked ? [$values[0]] : $values, 'rate limit class', $problems), $countsMarked];
    }

    /**
     * Values of a catalogue, each once.
     *
     * @template TCase of \BackedEnum
     *
     * @param  class-string<TCase>  $catalogue  The enum.
     * @param  list<string>  $values  The middleware's parameters.
     * @param  string  $what  What a value is, for a problem.
     * @param  list<string>  $problems  The problems met so far.
     * @return list<TCase>
     *
     * @param-out list<string> $problems
     */
    private function many(string $catalogue, array $values, string $what, array &$problems): array
    {
        $cases = [];
        foreach ($values as $value) {
            $case = $catalogue::tryFrom($value);
            if ($case === null) {
                $problems[] = "names the {$what} '{$value}', which is not in the catalogue";
            } elseif (in_array($case, $cases, true)) {
                $problems[] = "names the {$what} '{$value}' twice";
            } else {
                $cases[] = $case;
            }
        }

        return $cases;
    }

    /**
     * A declaration that takes no value.
     *
     * @param  string  $name  The middleware's class.
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     *
     * @param-out list<string> $problems
     */
    private function none(string $name, array $values, array &$problems): bool
    {
        if ($values !== []) {
            $problems[] = 'gives '.class_basename($name).' a value, where it takes none';
        }

        return true;
    }

    /**
     * The answer's status: a success status other than 200 or 204, which are the defaults.
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     *
     * @param-out list<string> $problems
     */
    private function status(array $values, array &$problems): ?int
    {
        if (count($values) !== 1 || ! in_array($values[0], ['201', '202', '204'], true)) {
            $problems[] = 'declares an answer status that is not 201, 202 or 204';

            return null;
        }

        return (int) $values[0];
    }

    /**
     * Where the controller breaks the rule: `App\Http\Controllers\Api\<Tag>\<OperationId>`, a class with
     * `__invoke`.
     *
     * @param  Route  $route  The route.
     * @return list<string>
     */
    private function controllerProblems(Route $route): array
    {
        $controller = $route->getControllerClass();
        if ($controller === null) {
            return ['has no controller class'];
        }
        if (preg_match('/^'.preg_quote(self::CONTROLLER_NAMESPACE, '/').'[A-Z][A-Za-z0-9]*\\\\[A-Z][A-Za-z0-9]*$/', $controller) !== 1) {
            return ["names the controller {$controller}, which is not App\\Http\\Controllers\\Api\\<Tag>\\<OperationId>"];
        }
        // A route written with the class alone (`Controller::class`) names the class as its action method.
        if (! class_exists($controller) || ! method_exists($controller, '__invoke') || ! in_array($route->getActionMethod(), ['__invoke', $controller], true)) {
            return ["names the controller {$controller}, which is not a single-action controller"];
        }

        return [];
    }

    /**
     * The route's own middleware, as strings.
     *
     * @param  Route  $route  The route.
     * @return list<string>
     */
    private function middlewareOf(Route $route): array
    {
        return array_values(array_filter($route->middleware(), 'is_string'));
    }
}
