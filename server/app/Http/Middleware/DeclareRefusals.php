<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\System\AlertHandler;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declared by an operation whose own code can refuse (docs/design.md API-3, API-1): the refusal codes it
 * can answer, beyond the ones the API layer gives for its declarations. An operation that answers a code
 * it did not declare has a defect, which is logged as an error; the answer still leaves as it is, since
 * the caller is owed the refusal.
 *
 * Declared on a route as `DeclareRefusals::using(RefusalCode::InChargeElsewhere)`.
 */
final readonly class DeclareRefusals
{
    /**
     * @param  OperationDeclarations  $operations  Reads the operation's declarations.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private OperationDeclarations $operations,
        private LoggerInterface $log,
    ) {}

    /**
     * The declaration of the refusals a route's operation can answer.
     *
     * @param  RefusalCode  ...$codes  The codes.
     */
    public static function using(RefusalCode ...$codes): string
    {
        return self::class.':'.implode(',', array_map(static fn (RefusalCode $code): string => $code->value, $codes));
    }

    /**
     * Log an answer the operation did not declare.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The operation.
     * @param  string  ...$codes  The declared codes.
     */
    public function handle(Request $request, Closure $next, string ...$codes): Response
    {
        $response = $next($request);
        $route = $request->route();
        if ($response instanceof RefusalResponse && $route instanceof Route
            && ! in_array($response->refusal->code, $this->operations->read($route)->answerableRefusals(), true)) {
            $operationId = $this->operations->operationId($route);
            $this->log->error('An operation answered a refusal it does not declare', [
                'operationId' => $operationId,
                'code' => $response->refusal->codeText(),
                AlertHandler::ABOUT => 'operation '.$operationId,
            ]);
        }

        return $response;
    }
}
