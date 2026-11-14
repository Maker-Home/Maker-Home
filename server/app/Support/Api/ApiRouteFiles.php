<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Middleware\FirstPartyOnly;
use Illuminate\Routing\Router;

/**
 * How the API's route files are loaded (docs/design.md API-10, API-13): every file of the folder, in name
 * order, under `/api/v1` and in the `api` group. A file whose name begins `frontend` holds the operations
 * only a first-party frontend may call, and is loaded under a group that applies the first-party step as
 * well ({@see FirstPartyOnly}), so an operation written in one cannot lack it. Which file that is, is the
 * declarations' one rule ({@see OperationDeclarations::routeFileMiddleware()}), which the route walk
 * loads the folder by as well.
 */
final readonly class ApiRouteFiles
{
    /**
     * @param  Router  $router  Laravel's router.
     */
    public function __construct(private Router $router) {}

    /**
     * Load every route file of a folder.
     *
     * @param  string  $folder  The folder of route files.
     */
    public function load(string $folder): void
    {
        $files = glob($folder.'/*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $this->router->prefix('api/v1')->middleware(self::middlewareOf($file))->group($file);
        }
    }

    /**
     * The middleware a route file is loaded under.
     *
     * @param  string  $file  The file's path.
     * @return list<string>
     */
    public static function middlewareOf(string $file): array
    {
        return OperationDeclarations::routeFileMiddleware($file);
    }
}
