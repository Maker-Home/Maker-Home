<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Contract\RateLimitTargetKind;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\RateLimitTarget;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declared by an operation whose limit is also counted by what it is aimed at (docs/design.md SEC-7,
 * API-10, R47, R181): the value the call names, kept on the request as its {@see RateLimitTarget} just
 * before the step of the operation's rate limit class counts it, beside its source. The step for the
 * input comes later, so the value is read as it was sent: a field of the body or the query, or the id a
 * parameter of the path names. A field that was not sent, or sent as no text or number, is counted as one
 * target of its own, which the input then refuses where the field is required, so no call goes uncounted.
 *
 * Declared on a route beside its rate limit class, and only for a class that counts a target, as
 * `CountTarget::field('address')`, `CountTarget::pathRecord('eventId')`, `CountTarget::caller()` or, for
 * an address a person typed for their own messages, `CountTarget::typedAddress('address')`. A typed
 * address is counted by its own setting under one count every class shares, the count
 * {@see RateLimitTarget::typedAddress()} keeps for any mail to that address (SEC-14), so a declared
 * target and a target the code keeps add to the same count. The numbers are settings.
 *
 * The caller is counted by their person, and a caller with none, a key or nobody, by the address the
 * API layer works out for the call: for a first-party frontend's call that is the address it states, so
 * the target is the same one the first-party step reads (SEC-54).
 */
final readonly class CountTarget
{
    /**
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     */
    public function __construct(private AddressFingerprints $fingerprints) {}

    /**
     * The declaration of a limit counted by the value of a field of the input.
     *
     * @param  string  $field  The field, at the top of the body or the query, as the rules write its key.
     */
    public static function field(string $field): string
    {
        return self::class.':'.RateLimitTargetKind::Field->value.','.$field;
    }

    /**
     * The declaration of a limit counted by the id one parameter of the path names.
     *
     * @param  string  $parameter  The path's parameter, such as `eventId`.
     */
    public static function pathRecord(string $parameter): string
    {
        return self::class.':'.RateLimitTargetKind::PathRecord->value.','.$parameter;
    }

    /**
     * The declaration of a limit counted by the caller.
     */
    public static function caller(): string
    {
        return self::class.':'.RateLimitTargetKind::Caller->value;
    }

    /**
     * The declaration of a limit counted by an address a person typed for their own messages, the value
     * of a field of the input (SEC-14).
     *
     * @param  string  $field  The field that holds the address.
     */
    public static function typedAddress(string $field): string
    {
        return self::class.':'.RateLimitTargetKind::TypedAddress->value.','.$field;
    }

    /**
     * Keep the call's target on the request, for the rate limit step.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $kind  What the target is, a {@see RateLimitTargetKind} value.
     * @param  string  $name  The field or the path's parameter; empty for the caller.
     *
     * @throws \LogicException When a target is already kept on the request: one call has one target.
     */
    public function handle(Request $request, Closure $next, string $kind, string $name = ''): Response
    {
        if (RateLimitTarget::of($request) !== null) {
            throw new \LogicException('A call is counted against one target, and this one already has one.');
        }
        $this->targetOf($request, RateLimitTargetKind::from($kind), $name)->keepOn($request);

        return $next($request);
    }

    /**
     * The target a call names.
     *
     * @param  Request  $request  The request.
     * @param  RateLimitTargetKind  $kind  What the target is.
     * @param  string  $name  The field or the path's parameter.
     */
    private function targetOf(Request $request, RateLimitTargetKind $kind, string $name): RateLimitTarget
    {
        if ($kind === RateLimitTargetKind::Caller) {
            $caller = Caller::of($request);
            if ($caller->personId !== null) {
                return new RateLimitTarget('caller:person:'.$caller->personId->value);
            }
            $address = AddressFacts::of($request)->callerAddress();

            return new RateLimitTarget('caller:address:'.(IpAddress::parse($address)?->countedAs() ?? $address));
        }
        $value = $kind === RateLimitTargetKind::PathRecord ? $this->pathValue($request, $name) : $this->fieldValue($request, $name);
        if ($value === null) {
            return new RateLimitTarget('unnamed:'.$kind->value.':'.$name);
        }

        return $kind === RateLimitTargetKind::TypedAddress
            ? RateLimitTarget::typedAddress($value, $this->fingerprints)
            : new RateLimitTarget($kind->value.':'.$name.':'.$value);
    }

    /**
     * The text a parameter of the path holds, as it was sent.
     *
     * @param  Request  $request  The request.
     * @param  string  $parameter  The parameter.
     */
    private function pathValue(Request $request, string $parameter): ?string
    {
        $route = $request->route();
        $value = $route instanceof Route ? $route->originalParameter($parameter) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The text a field holds, as it was sent: in a JSON body, a form body or the query.
     *
     * @param  Request  $request  The request.
     * @param  string  $field  The field.
     */
    private function fieldValue(Request $request, string $field): ?string
    {
        $body = [];
        if ($request->isJson()) {
            $decoded = json_decode($request->getContent(), true);
            $body = is_array($decoded) ? $decoded : [];
        } elseif ($request->getContent() !== '') {
            $body = $request->request->all();
        }
        $value = array_key_exists($field, $body) ? $body[$field] : $request->query->all()[$field] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
