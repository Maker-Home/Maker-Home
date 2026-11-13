<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Contract\AnswerSchemaCheck;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\DeclaredTypes;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Contract\PathParameterSchemas;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The contract part (docs/design.md API-1, API-2, D153, D171): the generator of `api/openapi.json` and of
 * the reference frontend's client, the comparison with the designed contract, the check against the
 * released one, and the check of an answer against what its operation declares.
 *
 * A part whose path has a parameter that is not an id declares what it holds in its own service
 * provider, through {@see PathParameterSchemas}, and a part that calls outside addresses declares each
 * call there, through {@see OutgoingWebhooks}.
 */
final class ContractServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's shared services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PathParameterSchemas::class);
        $this->app->singleton(OutgoingWebhooks::class);
        $this->app->singleton(DeclaredTypes::class);
        $this->app->singleton(AnswerSchemaCheck::class);
        $this->app->singleton(ContractFiles::class, static fn (Application $app): ContractFiles => new ContractFiles(dirname($app->basePath())));
    }
}
