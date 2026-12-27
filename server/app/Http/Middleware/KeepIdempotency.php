<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\Authorizer;
use App\Contracts\NamedLock;
use App\Contracts\PersonAuthorization;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Services\Api\IdempotencyKeyStore;
use App\Support\Api\Caller;
use App\Support\Api\IdempotencyClaim;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Api\StoredResponse;
use App\Support\PublicId;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * An `Idempotency-Key`, declared by an operation that takes one, and a repeat of the call with the same key
 * answered with the first answer (API-4).
 *
 * The step runs ahead of the reauthentication, so a repeat of a call that asked for a reauthentication each
 * time is answered with the first answer and not refused for a reauthentication already used. A key is the
 * caller's own: two callers never share one. A repeat must be the same request (method, path, query and
 * body), or it is refused. Two uses of one key at once wait for each other on a named lock, so the
 * operation runs once. The first successful answer is kept inside the operation's own transaction
 * ({@see WrapInTransaction}), so it is kept exactly when the change is; a refusal changes nothing and is not
 * kept, so a repeat of a refused call is tried afresh. Without the header the call is an ordinary one. A
 * kept answer that held people's records is answered again only while the permission function still shows
 * the caller every class of each person that it showed (SEC-10), and while the rule that named a person to
 * the caller beside those classes, as the roster names its people to an instructor
 * ({@see Reference::onRoster()}), still gives them: a caller who has since lost the view of a name is never
 * answered with it. Their repeat is passed on as a fresh call, whose own check answers as for nobody, and
 * whose answer, if it still held the person, would be withheld and its change rolled back by the answer
 * writer.
 */
final readonly class KeepIdempotency
{
    public const string HEADER = 'Idempotency-Key';

    /** What a key is: 16 to 128 printable ASCII characters, no space among them. */
    public const string KEY_PATTERN = '^[\x21-\x7E]{16,128}$';

    /** The purpose of the key a request's fingerprint is made under. */
    public const string PURPOSE_NAME = 'idempotentRequestFingerprints';

    /** How long a second use of a key waits for the first to finish, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  IdempotencyKeyStore  $store  The kept answers.
     * @param  NamedLock  $locks  The named locks.
     * @param  OperationDeclarations  $operations  Names the operation.
     * @param  Authorizer  $permissions  Says what the caller may see of each person a kept answer held.
     * @param  Container  $container  Makes the rule that gave a person a kept answer named by it.
     * @param  Keyring  $keyring  Gives the key a request's fingerprint is made under.
     */
    public function __construct(
        private IdempotencyKeyStore $store,
        private NamedLock $locks,
        private OperationDeclarations $operations,
        private Authorizer $permissions,
        private Container $container,
        private Keyring $keyring,
    ) {}

    /**
     * Answer a repeat with the first answer.
     *
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(self::HEADER);
        $route = $request->route();
        if ($key === null || ! $route instanceof Route) {
            return $next($request);
        }
        if (preg_match('/'.self::KEY_PATTERN.'/', $key) !== 1) {
            return new RefusalResponse(StandardRefusals::invalidArgument([self::HEADER => 'An idempotency key is 16 to 128 printable characters.']));
        }
        $claim = new IdempotencyClaim(
            Caller::of($request)->logName(),
            (string) $this->operations->operationId($route),
            $key,
            $this->fingerprint($request),
        );
        if (! $this->locks->acquireForSession($claim->lockName(), self::LOCK_WAIT_SECONDS)) {
            return new RefusalResponse(StandardRefusals::idempotencyKeyInFlight());
        }
        try {
            $first = $this->store->find($claim);
            if ($first !== null && $first->requestFingerprint !== $claim->requestFingerprint) {
                return new RefusalResponse(StandardRefusals::idempotencyKeyReused());
            }
            if ($first !== null && $this->stillShown($first, Caller::of($request))) {
                return $first->response();
            }
            $claim->keepOn($request);

            return $next($request);
        } finally {
            $this->locks->releaseForSession($claim->lockName());
        }
    }

    /**
     * What makes a repeat the same request: the HMAC-SHA-256 of its method, path, query and body as sent,
     * one to a line, in hexadecimal, under a key of the server's own. A body can hold a short secret, a
     * scanned credential among them, and a fingerprint made without a key would let a reader of the table
     * guess it. The body is hashed where the request keeps it, never joined into a second copy of it.
     */
    private function fingerprint(Request $request): string
    {
        $context = hash_init('sha256', HASH_HMAC, $this->keyring->derivedKey(new KeyPurpose(self::PURPOSE_NAME, 1)));
        hash_update($context, $request->getMethod()."\n".$request->getPathInfo()."\n".$request->getQueryString()."\n");
        hash_update($context, $request->getContent());

        return hash_final($context);
    }

    /**
     * Whether the caller may still see, of each person a kept answer held, every class it showed of them,
     * and is still given each person it named by a rule of their part, by that rule. A person the call
     * addresses by its path or its body is judged again by the steps before this one.
     */
    private function stillShown(StoredResponse $first, Caller $caller): bool
    {
        foreach ($first->people as $personId => $classes) {
            $id = PublicId::fromText($personId);
            if (! $id instanceof PublicId) {
                return false;
            }
            $seen = array_map(static fn (VisibilityClass $class): string => $class->value, $this->permissions->visibleClasses($caller, $id));
            if (array_diff($classes, $seen) !== []) {
                return false;
            }
        }
        foreach ($first->reached as $person) {
            $authorization = $this->container->make($person->type->authorization());
            if (! $authorization instanceof PersonAuthorization || ! $authorization->isStillGranted($caller, $person)) {
                return false;
            }
        }

        return true;
    }
}
