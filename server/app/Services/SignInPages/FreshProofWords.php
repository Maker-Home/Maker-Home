<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Models\SignIn\FreshProof;
use App\Services\Contract\DeclaredTypes;
use App\Support\Api\OperationDeclarations;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * What a fresh proof is about to allow, in the server's own words (docs/design.md SEC-59): the summary
 * the operation's controller declares, which is also the operation's summary in the contract, and the
 * records it was asked for. The client that asked has no say in the words.
 *
 * A record is named by its id, unless the part that owns its kind of path record gives words for it, so
 * the proof's page can say what it is about: the amount and the person of a payout of credit. A part
 * gives them from its service provider's `boot()`, by the name of the path parameter, read from the record
 * as stored and never from what the client sent:
 *
 *     $this->app->make(FreshProofWords::class)->describe('creditPayoutOrderId', fn (string $id): ?string => ...);
 *
 * One per process, so what the parts gave is kept.
 */
#[Singleton]
final class FreshProofWords
{
    /** @var array<string, Closure(string): ?string> The words of a record, by its path parameter. */
    private array $describers = [];

    /**
     * @param  Router  $router  The operations.
     * @param  OperationDeclarations  $operations  Tells an operation by its id.
     * @param  DeclaredTypes  $docs  Reads a controller's summary.
     */
    public function __construct(
        private readonly Router $router,
        private readonly OperationDeclarations $operations,
        private readonly DeclaredTypes $docs,
    ) {}

    /**
     * Give the words of the records one path parameter names.
     *
     * @param  string  $parameter  The path parameter, as the path writes it: `creditPayoutOrderId`.
     * @param  Closure(string): ?string  $words  The words of the record with that public id; null to name it by its id.
     *
     * @throws \LogicException When the parameter has words already.
     */
    public function describe(string $parameter, Closure $words): void
    {
        if (isset($this->describers[$parameter])) {
            throw new \LogicException("The records of {$parameter} have words already: one part owns a path record.");
        }
        $this->describers[$parameter] = $words;
    }

    /**
     * The action a proof is for, as one sentence.
     *
     * @param  FreshProof  $proof  The proof.
     */
    public function action(FreshProof $proof): string
    {
        $route = $this->routeOf($proof);
        $controller = $route?->getControllerClass();
        if ($controller !== null && class_exists($controller)) {
            $summary = $this->docs->summary(new \ReflectionClass($controller));
            if ($summary !== null) {
                return $summary.'.';
            }
        }

        return 'An action that asks you to prove who you are again.';
    }

    /**
     * The records it is for, each in its part's words or by its id; empty for an action on no one record.
     *
     * @param  FreshProof  $proof  The proof.
     * @return list<string>
     */
    public function records(FreshProof $proof): array
    {
        $parameters = $this->routeOf($proof)?->parameterNames() ?? [];
        $records = [];
        foreach ($proof->record_ids as $index => $id) {
            $describer = $this->describers[$parameters[$index] ?? ''] ?? null;
            $records[] = ($describer === null ? null : $describer($id)) ?? $id;
        }

        return $records;
    }

    /**
     * The route of the operation a proof is for; null where no operation has its id.
     *
     * @param  FreshProof  $proof  The proof.
     */
    private function routeOf(FreshProof $proof): ?Route
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $controller = $route->getControllerClass();
            if ($controller !== null && class_exists($controller) && $this->operations->isOperation($route) && $this->operations->operationId($route) === $proof->operation) {
                return $route;
            }
        }

        return null;
    }
}
