<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\RateLimits\TargetLimit;
use App\Enums\AddressVoucher;
use App\Enums\Contract\RateLimitTargetType;
use App\Enums\CredentialType;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\InputDefault;
use App\Support\PublicId;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declared by an operation whose limit is also counted by what it is aimed at (docs/design.md SEC-7,
 * SEC-10, SEC-63, API-10, R47, R181): the value the call names, counted against the operation's rate
 * limit class in a step of its own, apart from its source, which the rate limit step counts.
 *
 * The step comes once the caller is known to be allowed: after the first-party step, the scope, the
 * permission, the path's records and the permission for each. So a call refused for its credential, its
 * permission or its record moves no target's count, nobody who may not make the call can hold a target
 * over its number, and a caller who may not reach a record is answered not found whether others are
 * calling about it or not. It comes before the input is checked, so the value is read as it was sent: a
 * field of the body (JSON, or a form's fields) or the query, or the id a parameter of the path names. A
 * field left out is counted as the value its form request declares it is taken to be
 * ({@see InputDefault}), and the walk refuses a target on a field that may be left out and declares
 * none; a field sent as no text or number is counted as one target of its own, which the input then
 * refuses, so no call goes uncounted. Over its number the call is answered `overLimit` with
 * `Retry-After`.
 *
 * A target is named by its type, its field and a keyed digest of its value, so what a caller typed, or a
 * link's secret, is never kept or shown in the open and a value of any length or byte is one short
 * subject (LOG-3, SEC-28); a path's record by its id, which is a public id once the record is resolved.
 *
 * Declared on a route beside its rate limit class, and only for a class that counts a target, as
 * `CountTarget::field('code')`, `CountTarget::pathRecord('eventId')`, `CountTarget::caller()`, the
 * caller counted by a setting of its own as `CountTarget::caller('directorySearchesPerMinute')`, or, for
 * an address a person typed for their own messages, `CountTarget::typedAddress('address')`. A typed
 * address is counted by its own setting under one count every class shares, the count
 * {@see RateLimitTarget::typedAddress()} keeps for any mail to that address (SEC-14), so a declared
 * target and a target the code keeps add to the same count. The numbers are settings.
 *
 * The caller is counted by their person; a key alone by the key, so one key has one count wherever it
 * calls from and keys behind one address do not share one (D105); and a call with no credential, or a
 * first-party frontend's key stating the address of the person it calls for, by the address the API
 * layer works out for the call, the one the first-party step reads (SEC-54).
 */
final readonly class CountTarget
{
    /** The purpose of the key a target's value is digested under. */
    public const string PURPOSE_NAME = 'rateLimitTargets';

    /**
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     * @param  Keyring  $keyring  Gives the key a value is digested under.
     * @param  TargetLimit  $limit  Counts the target.
     * @param  OperationDeclarations  $operations  Reads the operation's class and form request.
     */
    public function __construct(
        private AddressFingerprints $fingerprints,
        private Keyring $keyring,
        private TargetLimit $limit,
        private OperationDeclarations $operations,
    ) {}

    /**
     * The declaration of a limit counted by the value of a field of the input.
     *
     * @param  string  $field  The field, at the top of the body or the query, as the rules write its key.
     */
    public static function field(string $field): string
    {
        return self::class.':'.RateLimitTargetType::Field->value.','.$field;
    }

    /**
     * The declaration of a limit counted by the id one parameter of the path names.
     *
     * @param  string  $parameter  The path's parameter, such as `eventId`.
     */
    public static function pathRecord(string $parameter): string
    {
        return self::class.':'.RateLimitTargetType::PathRecord->value.','.$parameter;
    }

    /**
     * The declaration of a limit counted by the caller.
     *
     * @param  ?string  $setting  The setting whose number the caller is counted by, under one count of
     *                            its own, in place of the class's; null for the class's number.
     */
    public static function caller(?string $setting = null): string
    {
        return self::class.':'.RateLimitTargetType::Caller->value.($setting === null ? '' : ','.$setting);
    }

    /**
     * The declaration of a limit counted by an address a person typed for their own messages, the value
     * of a field of the input (SEC-14).
     *
     * @param  string  $field  The field that holds the address.
     */
    public static function typedAddress(string $field): string
    {
        return self::class.':'.RateLimitTargetType::TypedAddress->value.','.$field;
    }

    /**
     * Count the call against its target, and refuse it when the target is over its number.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $type  What the target is, a {@see RateLimitTargetType} value.
     * @param  string  $name  The field or the path's parameter; for the caller, the setting it is counted
     *                        by, or empty for the class's number.
     *
     * @throws \LogicException When the request has no route, or its operation does not declare itself whole.
     */
    public function handle(Request $request, Closure $next, string $type, string $name = ''): Response
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            throw new \LogicException('A target is counted for an operation, and this request has no route.');
        }
        $declared = $this->operations->read($route);
        $target = $this->targetOf($request, $route, RateLimitTargetType::from($type), $name);
        $refused = $this->limit->limitTarget($declared->rateLimitClass, $target);

        return $refused ?? $next($request);
    }

    /**
     * The target a call names.
     *
     * @param  Request  $request  The request.
     * @param  Route  $route  Its route.
     * @param  RateLimitTargetType  $type  What the target is.
     * @param  string  $name  The field or the path's parameter; for the caller, the setting it is counted
     *                        by, or empty.
     */
    private function targetOf(Request $request, Route $route, RateLimitTargetType $type, string $name): RateLimitTarget
    {
        if ($type === RateLimitTargetType::Caller) {
            return new RateLimitTarget($this->callerSubject($request), $name === '' ? null : $name);
        }
        $value = $type === RateLimitTargetType::PathRecord ? $this->pathValue($route, $name) : $this->fieldValue($request, $route, $name);
        if ($value === null) {
            return new RateLimitTarget('unnamed:'.$type->value.':'.$name);
        }
        if ($type === RateLimitTargetType::TypedAddress) {
            return RateLimitTarget::typedAddress($value, $this->fingerprints);
        }
        $shown = $type === RateLimitTargetType::PathRecord && PublicId::fromText($value) instanceof PublicId ? $value : $this->digest($value);

        return new RateLimitTarget($type->value.':'.$name.':'.$shown);
    }

    /**
     * The caller as a target: their person; a key alone by the key; otherwise the caller's address, an
     * IPv6 address by its /64.
     *
     * @param  Request  $request  The request.
     */
    private function callerSubject(Request $request): string
    {
        $caller = Caller::of($request);
        if ($caller->personId !== null) {
            return 'caller:person:'.$caller->personId->value;
        }
        $facts = AddressFacts::of($request);
        if ($caller->credential === CredentialType::IntegrationKey && $caller->integrationKeyId !== null && $facts->vouchedBy !== AddressVoucher::FrontendKey) {
            return 'caller:key:'.$caller->integrationKeyId->value;
        }
        $address = $facts->callerAddress();

        return 'caller:address:'.(IpAddress::parse($address)?->countedAs() ?? $address);
    }

    /**
     * A value as a target names it: a digest under a key of its own, in hexadecimal.
     *
     * @param  string  $value  The value as it was sent.
     */
    private function digest(string $value): string
    {
        return hash_hmac('sha256', $value, $this->keyring->derivedKey(new KeyPurpose(self::PURPOSE_NAME, 1)));
    }

    /**
     * The text a parameter of the path holds, as it was sent.
     *
     * @param  Route  $route  The request's route.
     * @param  string  $parameter  The parameter.
     */
    private function pathValue(Route $route, string $parameter): ?string
    {
        $value = $route->originalParameter($parameter);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The text a field holds, as it was sent: in a JSON body, a form's fields or the query; for a field
     * left out, the value the form request declares it is taken to be, where it declares one.
     *
     * @param  Request  $request  The request.
     * @param  Route  $route  Its route.
     * @param  string  $field  The field.
     */
    private function fieldValue(Request $request, Route $route, string $field): ?string
    {
        if ($request->isJson()) {
            $decoded = json_decode($request->getContent(), true);
            $body = is_array($decoded) ? $decoded : [];
        } else {
            $body = $request->request->all();
        }
        $query = $request->query->all();
        if (array_key_exists($field, $body)) {
            $value = $body[$field];
        } elseif (array_key_exists($field, $query)) {
            $value = $query[$field];
        } else {
            $value = $this->defaultOf($route, $field);
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The value a field left out is taken to be, as its form request declares it, if it declares one.
     *
     * @param  Route  $route  The request's route.
     * @param  string  $field  The field.
     */
    private function defaultOf(Route $route, string $field): string|int|float|bool|null
    {
        $request = $this->operations->formRequestOf((string) $route->getControllerClass());
        if ($request === null) {
            return null;
        }
        foreach ((new \ReflectionClass($request))->getAttributes(InputDefault::class) as $attribute) {
            $declared = $attribute->newInstance();
            if ($declared->field === $field) {
                return $declared->value;
            }
        }

        return null;
    }
}
