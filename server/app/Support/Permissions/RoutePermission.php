<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Verb;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\PermissionRoute;
use App\Support\Contract\ContractFrame;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Works out the permission a route's form asks (docs/design.md API-10, PRM-1, PRM-15): the one reader of the
 * rule, for the permission middleware, the reader of declarations and the generator of the catalogue alike.
 *
 * A key is `area.resource.action` for every record, or `area.resource.mine.action` for a record that is the
 * caller's. The path is read after `api/v1`. A word that is a case of {@see Verb}, the path's last word under
 * POST, is the action, and the resource is read from the words before it; otherwise the action is the
 * method's: GET is view, POST create, PUT and PATCH edit, DELETE delete. The resource is the last word of the
 * path that is not an id in braces and not `current`, in the singular, unless the form names it. The area is
 * the area of the tag the route's controller is filed under.
 *
 * A preview asks what the route of the operation it names works out, found once among the router's routes
 * and kept for the process.
 */
#[Singleton]
final class RoutePermission
{
    /** The prefix every operation's path is read after. */
    public const string PREFIX = 'api/v1';

    /** The key of All permissions. */
    public const string ALL_PERMISSIONS = 'system.globalAdmin';

    /** The word between the resource and the action of a key for a record that is the caller's. */
    public const string MINE = 'mine';

    /** Each method's action, for a path that does not end in a verb. */
    private const array ACTIONS = ['GET' => 'view', 'HEAD' => 'view', 'POST' => 'create', 'PUT' => 'edit', 'PATCH' => 'edit', 'DELETE' => 'delete'];

    /** @var array<string, string> The key each previewed operation asks, by its id, once worked out. */
    private array $previewed = [];

    /** @var array<string, true> The previewed operations whose key is being worked out now, by their id. */
    private array $previewing = [];

    /**
     * @param  ContractFrame  $frame  The tags, with the area of each.
     * @param  ?Router  $router  The router whose routes a preview's operation is found among; none where no
     *                           preview is read.
     */
    public function __construct(
        private readonly ContractFrame $frame,
        private readonly ?Router $router = null,
    ) {}

    /**
     * The key a route's form asks.
     *
     * @param  string  $method  The route's method.
     * @param  string  $uri  The path, as the route writes it, such as `api/v1/sessions/{sessionId}/publish`.
     * @param  string  $controller  The controller's class, whose folder is the tag.
     * @param  PermissionRoute  $form  The form.
     *
     * @throws \LogicException When the path names no resource, the tag has no area, or a preview's operation
     *                         is no route's or declares no form.
     */
    public function keyOf(string $method, string $uri, string $controller, PermissionRoute $form): string
    {
        if ($form->form === PermissionRoute::ALL_PERMISSIONS) {
            return self::ALL_PERMISSIONS;
        }
        if ($form->form === PermissionRoute::PREVIEW) {
            return $this->previewed[$form->part(PermissionRoute::OPERATION)[0]] ??= $this->previewKey($form->part(PermissionRoute::OPERATION)[0]);
        }
        $area = $this->frame->areaOf(self::tagOf($controller))->value;
        $method = strtoupper($method);
        $action = $form->part(PermissionRoute::ACTION)[0] ?? self::verbOf($method, $uri)->value ?? self::ACTIONS[$method] ?? throw new \LogicException("The method {$method} has no action.");
        $resource = match ($form->form) {
            PermissionRoute::PART_OF => $form->part(PermissionRoute::RECORD)[0],
            default => $form->part(PermissionRoute::RESOURCE)[0] ?? self::ruleResource($method, $uri) ?? throw new \LogicException("The path {$uri} names no resource."),
        };
        if ($form->form === PermissionRoute::PART_OF) {
            $action = in_array($method, ['GET', 'HEAD'], true) ? 'view' : 'edit';
        }

        return implode('.', [$area, $resource, ...($form->asksMineKey() ? [self::MINE] : []), $action]);
    }

    /**
     * The mine key beside an every-record key: `area.resource.mine.action`.
     *
     * @param  string  $key  The every-record key.
     */
    public static function mineKeyOf(string $key): string
    {
        $parts = explode('.', $key);
        if (count($parts) !== 3) {
            return $key;
        }

        return implode('.', [$parts[0], $parts[1], self::MINE, $parts[2]]);
    }

    /**
     * Whether a key is a mine key, `area.resource.mine.action`.
     *
     * @param  string  $key  The key.
     */
    public static function isMineKey(string $key): bool
    {
        $parts = explode('.', $key);

        return count($parts) === 4 && $parts[2] === self::MINE;
    }

    /**
     * The verb a path ends in, where it is a POST whose last word is a case of {@see Verb}.
     *
     * @param  string  $method  The method.
     * @param  string  $uri  The path.
     */
    public static function verbOf(string $method, string $uri): ?Verb
    {
        $words = self::segments($uri);

        return strtoupper($method) === 'POST' && $words !== [] ? Verb::tryFrom($words[count($words) - 1]) : null;
    }

    /**
     * The resource the rule reads from a path: its last word, before a verb it ends in, that is not an id
     * in braces and not `current`, in the singular.
     *
     * @param  string  $method  The method.
     * @param  string  $uri  The path.
     * @return ?string Null where the path names no word but a verb.
     */
    public static function ruleResource(string $method, string $uri): ?string
    {
        $words = self::segments($uri);
        if (self::verbOf($method, $uri) !== null) {
            array_pop($words);
        }
        foreach (array_reverse($words) as $word) {
            if ($word !== 'current' && ! str_starts_with($word, '{')) {
                return self::singular($word);
            }
        }

        return null;
    }

    /**
     * The resources that the routes at one address name by `resource:`: the name the API gives the record there,
     * where it is not the path's word. The routes at the address are its standard methods and its custom methods, a
     * POST whose path is the address and a verb (`…/{taskId}/take`), since a record whose acts are all custom
     * methods has no route at its address alone. None where no router is given.
     *
     * @param  string  $uri  The address, its segments joined, as `task lists/{taskListKey}/tasks/{taskId}`.
     * @return list<string>
     */
    public function resourcesNamedAt(string $uri): array
    {
        $named = [];
        foreach ($this->router?->getRoutes()->getRoutes() ?? [] as $other) {
            $segments = RoutePermission::segments($other->uri());
            $at = implode('/', $segments) === $uri
                || (implode('/', array_slice($segments, 0, -1)) === $uri && in_array('POST', $other->methods(), true) && self::verbOf('POST', $other->uri()) !== null);
            if (! $at) {
                continue;
            }
            foreach (array_filter($other->middleware(), 'is_string') as $middleware) {
                [$name, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');
                $values = $parameters === '' ? [] : explode(',', $parameters);
                if ($name !== CheckPermission::class || ! in_array($values[0] ?? '', PermissionRoute::FORMS, true)) {
                    continue;
                }
                try {
                    $named = [...$named, ...PermissionRoute::parse($values)->part(PermissionRoute::RESOURCE)];
                } catch (\InvalidArgumentException) {
                    continue;
                }
            }
        }

        return array_values(array_unique($named));
    }

    /**
     * A word in the singular: `people` is `person`; a word ending `ies` ends `y`; one ending `sses`, `xes`
     * or `ches` drops `es`; any other ending `s` but `ss` drops `s`; any other stands.
     *
     * @param  string  $word  The word.
     */
    public static function singular(string $word): string
    {
        return match (true) {
            $word === 'people' => 'person',
            str_ends_with($word, 'ies') => substr($word, 0, -3).'y',
            str_ends_with($word, 'sses'), str_ends_with($word, 'xes'), str_ends_with($word, 'ches') => substr($word, 0, -2),
            str_ends_with($word, 's') && ! str_ends_with($word, 'ss') => substr($word, 0, -1),
            default => $word,
        };
    }

    /**
     * The tag of an operation: the folder its controller is in, in lowerCamelCase.
     *
     * @param  string  $controller  The controller's class.
     */
    public static function tagOf(string $controller): string
    {
        $segments = explode('\\', $controller);

        return lcfirst($segments[count($segments) - 2] ?? '');
    }

    /**
     * A path's segments after the prefix.
     *
     * @param  string  $uri  The path, as the route writes it.
     * @return list<string>
     */
    public static function segments(string $uri): array
    {
        $path = trim($uri, '/');
        if (str_starts_with($path.'/', self::PREFIX.'/')) {
            $path = substr($path, strlen(self::PREFIX) + 1);
        }

        return $path === '' ? [] : explode('/', $path);
    }

    /**
     * The key of the operation a preview names, from its route's form.
     *
     * @param  string  $operationId  The operation's id.
     *
     * @throws \LogicException When no operation's route under the prefix is that operation's, it declares no
     *                         permission, or the previews it leads through come back to it.
     */
    private function previewKey(string $operationId): string
    {
        if (isset($this->previewing[$operationId])) {
            throw new \LogicException("The preview of {$operationId} comes back to itself.");
        }
        $this->previewing[$operationId] = true;
        try {
            foreach ($this->router?->getRoutes()->getRoutes() ?? [] as $route) {
                $controller = (string) $route->getControllerClass();
                if (str_starts_with($route->uri().'/', self::PREFIX.'/') && lcfirst(substr((string) strrchr('\\'.$controller, '\\'), 1)) === $operationId) {
                    return $this->keyOfRoute($route) ?? throw new \LogicException("The operation {$operationId}, which a preview names, declares no permission.");
                }
            }
        } finally {
            unset($this->previewing[$operationId]);
        }

        throw new \LogicException("No route is the operation {$operationId}, which a preview names.");
    }

    /**
     * The key a route's form asks, or what a route of today's forms names; null for a public route or one
     * that declares no permission.
     *
     * @param  Route  $route  The route.
     */
    private function keyOfRoute(Route $route): ?string
    {
        foreach ($route->middleware() as $middleware) {
            if (! str_starts_with($middleware, CheckPermission::class.':')) {
                continue;
            }
            $values = explode(',', substr($middleware, strlen(CheckPermission::class) + 1));
            if (in_array($values[0], PermissionRoute::FORMS, true)) {
                return $this->keyOf($route->methods()[0], $route->uri(), (string) $route->getControllerClass(), PermissionRoute::parse($values));
            }

            return $values[0] === CheckPermission::PUBLIC ? null : $values[0];
        }

        return null;
    }
}
