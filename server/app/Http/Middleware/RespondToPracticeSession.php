<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Services\Permissions\RecordPermissions;
use App\Services\Sessions\Practice\PracticeAnswerer;
use App\Services\Sessions\Practice\PracticeAuthorization;
use App\Services\Sessions\Practice\PracticeWriter;
use App\Support\Api\Caller;
use App\Support\Api\IfMatchTag;
use App\Support\Api\InputIdNames;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PracticeCall;
use App\Support\Api\RecordTag;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * The step that answers the practice session (docs/design.md EVT-48), right after the ids of the input are
 * resolved and before an idempotency key's kept answer is looked for: by then who calls, their rate limit, their
 * scope, the operation's permission, the input and every id are judged as for any session, so a refusal of those is
 * the real one. A call marked as one on the practice session ({@see PracticeCall}), and a list's call whose filter
 * names it, for a caller it is given ({@see PracticeAuthorization}) whose path names no record but their own person, is
 * answered here, by the one practice answerer ({@see PracticeAnswerer}): the operation's own code never runs, no
 * transaction is opened, and no answer is kept for an idempotency key. A write that takes the version a client
 * drew is held to it as any write is, `If-Match` and all. Its answer is written by the practice session's answer
 * writer ({@see PracticeWriter}) with the operation's own status. An operation the card does not make on a session
 * is answered as an id that names nothing: on the path's practice id as the path step answers one, on the
 * input's as the step of the input's ids does, and a list whose filter alone names it lists as for any id.
 */
final readonly class RespondToPracticeSession
{
    /**
     * @param  OperationDeclarations  $operations  What the operation declares.
     * @param  PracticeAnswerer  $answerer  Answers the practice session.
     * @param  PracticeAuthorization  $authorization  Whether the caller is given the practice session.
     * @param  PracticeWriter  $writer  Writes the answer.
     * @param  RecordPermissions  $records  What an id that names nothing is answered.
     * @param  RefusedPermissions  $refusals  Counts an id that names nothing as a security event.
     * @param  Container  $container  Holds the form request the input step made.
     */
    public function __construct(
        private OperationDeclarations $operations,
        private PracticeAnswerer $answerer,
        private PracticeAuthorization $authorization,
        private PracticeWriter $writer,
        private RecordPermissions $records,
        private RefusedPermissions $refusals,
        private Container $container,
    ) {}

    /**
     * Answer a call on the practice session, and pass any other on.
     *
     * @param  Request  $request  The request, past the step that resolves the input's ids.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return $next($request);
        }
        $input = $this->inputOf($request, $route);
        $call = PracticeCall::find($request) ?? $this->filtered($request, $input);
        if ($call === null) {
            return $next($request);
        }
        $declared = $this->operations->read($route);
        $caller = Caller::of($request);
        $path = self::pathOf($route);
        $refused = $this->stale($request, $path, $caller);
        $answer = $refused ?? $this->answerer->answer((string) $declared->operationId, $path, $input, $caller);
        if ($answer === null) {
            if ($call->pathParameter !== null) {
                if (! $declared->isPublic()) {
                    $this->refusals->countPermissionRefusal($caller->logName());
                }

                return new RefusalResponse($this->records->missing($declared, $caller, $call->pathParameter, []));
            }
            if ($call->inputField !== null) {
                $this->refusals->countPermissionRefusal($caller->logName());

                return new RefusalResponse(ResolveInputIds::unknown($call->inputField));
            }

            return $next($request);
        }
        $response = $this->writer->write($answer, $request);
        if ($response->isSuccessful() && $declared->responseStatus !== null) {
            $response->setStatusCode($declared->responseStatus);
        }

        return $response;
    }

    /**
     * The mark of a list's call whose filter of an id names the practice session, by a caller given it, whose path
     * names no record but the caller's own person; null for any other. Only a field the operation's request
     * declares and the table of ids names ({@see InputIdNames}) is a filter of an id: any other field that holds
     * words shaped as a practice id is no practice call.
     *
     * @param  Request  $request  The request.
     * @param  array<string, mixed>  $input  The query, as the operation's request validated it.
     */
    private function filtered(Request $request, array $input): ?PracticeCall
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return null;
        }
        $filters = array_filter($input, static fn (mixed $value, string $field): bool => InputIdNames::parameterOf($field) !== null && PracticeCall::names($value), ARRAY_FILTER_USE_BOTH);
        if ($filters === []) {
            return null;
        }
        $caller = Caller::of($request);
        foreach (ResolvedPath::find($request)->records ?? [] as $record) {
            if (! $record instanceof Model || $record->getAttribute('public_id') !== $caller->signedInPersonId()?->value) {
                return null;
            }
        }

        return $this->authorization->isAuthorized($caller) ? new PracticeCall(null) : null;
    }

    /**
     * The refusal of a write whose `If-Match` is not the version of the practice record it takes, as the
     * transaction's first act refuses one on a real record; null where it is, or where the write takes none.
     *
     * @param  Request  $request  The request.
     * @param  array<string, string>  $path  The path's ids.
     * @param  Caller  $caller  Who is calling.
     */
    private function stale(Request $request, array $path, Caller $caller): ?Refusal
    {
        $sent = IfMatchTag::on($request);
        $record = $sent === null || ! isset($path[$sent->of]) ? null : $this->answerer->current($sent->of, $path[$sent->of], $caller);
        if ($sent === null || $record === null) {
            return null;
        }
        if ($sent->tag === null) {
            return StandardRefusals::ifMatchNeeded();
        }
        if (! RecordTag::isTag($sent->tag)) {
            return StandardRefusals::ifMatchMalformed();
        }
        $tag = $this->writer->tagOf($record, $caller, RecordTag::isRowTag($sent->tag));

        return $tag !== null && hash_equals($tag, $sent->tag) ? null : StandardRefusals::changedSinceRead();
    }

    /**
     * The path's ids by parameter: a practice id as it arrived, and a record resolved by its public id.
     *
     * @param  Route  $route  The route.
     * @return array<string, string>
     */
    private static function pathOf(Route $route): array
    {
        $path = [];
        foreach ($route->parameters() as $name => $value) {
            $id = $value instanceof Model ? $value->getAttribute('public_id') : $value;
            if (is_string($id)) {
                $path[$name] = $id;
            }
        }

        return $path;
    }

    /**
     * The input as the operation's form request validated it; none for an operation that takes none.
     *
     * @param  Request  $request  The request.
     * @param  Route  $route  The route.
     * @return array<string, mixed>
     */
    private function inputOf(Request $request, Route $route): array
    {
        $formClass = ResolveInputIds::formRequestOf($route);
        $form = $formClass !== null && $this->container->bound($formClass) ? $this->container->make($formClass) : null;

        return $form instanceof FormRequest ? $form->validated() : [];
    }
}
