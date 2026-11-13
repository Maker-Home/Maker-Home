<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Models\SignIn\FreshProof;
use App\Services\Contract\DeclaredTypes;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Router;

/**
 * What a fresh proof is about to allow, in the server's own words (docs/design.md SEC-59): the summary
 * the operation's controller declares, which is also the operation's summary in the contract, and the
 * records it was asked for. The client that asked has no say in the words.
 */
final readonly class FreshProofWords
{
    /**
     * @param  Router  $router  The operations.
     * @param  OperationDeclarations  $operations  Tells an operation by its id.
     * @param  DeclaredTypes  $docs  Reads a controller's summary.
     */
    public function __construct(
        private Router $router,
        private OperationDeclarations $operations,
        private DeclaredTypes $docs,
    ) {}

    /**
     * The action a proof is for, as one sentence.
     *
     * @param  FreshProof  $proof  The proof.
     */
    public function action(FreshProof $proof): string
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $controller = $route->getControllerClass();
            if ($controller === null || ! class_exists($controller) || ! $this->operations->isOperation($route) || $this->operations->operationId($route) !== $proof->operation) {
                continue;
            }
            $summary = $this->docs->summary(new \ReflectionClass($controller));
            if ($summary !== null) {
                return $summary.'.';
            }
        }

        return 'An action that asks you to prove who you are again.';
    }

    /**
     * The records it is for, as their ids; empty for an action on no one record.
     *
     * @param  FreshProof  $proof  The proof.
     * @return list<string>
     */
    public function records(FreshProof $proof): array
    {
        return $proof->record_ids;
    }
}
