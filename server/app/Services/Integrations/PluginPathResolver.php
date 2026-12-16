<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\PathRecordResolver;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\MissingPlugin;
use App\Support\PublicId;
use Illuminate\Routing\Router;

/**
 * Resolves `pluginId` in a path (docs/design.md SEC-10, INT-15): an installed plugin, by its id. A plugin
 * whose folder is gone, or whose manifest no longer reads, is not found, like one that never was, except
 * to an operation that takes one: an operation says so by the type of its parameter, which accepts a
 * {@see MissingPlugin}, and is then given the plugin as its record knows it. Only Disable takes one, so an
 * admin can always switch off a plugin that is on.
 */
final readonly class PluginPathResolver implements PathRecordResolver
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins, and those that are on whose folder is gone.
     * @param  Router  $router  The operation being answered, whose parameter's type says whether it takes a missing plugin.
     */
    public function __construct(
        private PluginRegistry $registry,
        private Router $router,
    ) {}

    /**
     * The plugin an id names: an installed one, or, for an operation that takes one, one that is on whose
     * folder is gone.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): InstalledPlugin|MissingPlugin|null
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }
        $plugin = $this->registry->find($value);
        if ($plugin !== null || ! $this->operationTakesMissing()) {
            return $plugin;
        }
        foreach ($this->registry->missing() as $missing) {
            if ($missing->id->value === $value) {
                return $missing;
            }
        }

        return null;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }

    /**
     * Whether the operation being answered takes a missing plugin: a parameter of its controller accepts
     * one.
     */
    private function operationTakesMissing(): bool
    {
        $controller = $this->router->current()?->getControllerClass();
        if ($controller === null || ! method_exists($controller, '__invoke')) {
            return false;
        }
        foreach ((new \ReflectionMethod($controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];
            foreach ($types as $one) {
                if ($one instanceof \ReflectionNamedType && $one->getName() === MissingPlugin::class) {
                    return true;
                }
            }
        }

        return false;
    }
}
