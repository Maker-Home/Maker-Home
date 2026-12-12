<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Services\Contract\DeclaredTypes;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Contracts\Foundation\CachesRoutes;

/**
 * The answer writer's plan of every resource class's fields ({@see FieldPlan}), read once per class per
 * process, so a list writes each of its items without reading a mark or parsing a doc type again
 * ({@see ResponseWriter}).
 *
 * In production it is seeded from the compiled file, {@see FILE} beside the route cache, which
 * `mh catalogues cache` builds and `mh update` builds again with the routes; a class the file does not
 * hold is read from its code, as everywhere else. In development and in a test run the file is never
 * read: every plan is read from the code as it is ({@see load()}).
 */
final class ResourceFieldCatalogue
{
    /** The compiled file's name, in the folder of the route cache. */
    public const string FILE = 'catalogues.php';

    /** The key of this catalogue in the compiled file. */
    public const string KEY = 'answerFields';

    /** @var array<string, array<string, FieldPlan>> The plans read so far, by class. */
    private array $plans = [];

    /**
     * @param  DeclaredTypes  $types  Reads a field's doc type.
     * @param  array<mixed>  $compiled  The compiled plans, by class, as {@see compute()} gives them; empty for none.
     */
    public function __construct(
        private readonly DeclaredTypes $types = new DeclaredTypes,
        private readonly array $compiled = [],
    ) {}

    /**
     * The catalogue this process uses: in production seeded from the compiled file where it holds this
     * catalogue, and otherwise, or anywhere else, reading every plan from the code.
     *
     * @param  RuntimeEnvironment  $environment  The environment this process runs in.
     * @param  string  $file  The compiled file.
     */
    public static function load(RuntimeEnvironment $environment, string $file): self
    {
        if (! $environment->isProduction() || ! is_file($file)) {
            return new self;
        }
        $catalogues = require $file;
        $compiled = is_array($catalogues) ? $catalogues[self::KEY] ?? null : null;

        return new self(compiled: is_array($compiled) ? $compiled : []);
    }

    /**
     * The compiled file: beside the route cache, in the folder `APP_ROUTES_CACHE` names.
     *
     * @param  object  $app  The application, which keeps the route cache ({@see CachesRoutes}).
     *
     * @throws \LogicException When the application keeps no route cache.
     */
    public static function fileOf(object $app): string
    {
        if (! $app instanceof CachesRoutes) {
            throw new \LogicException('The application keeps no route cache, so the compiled catalogue has no folder.');
        }

        return dirname($app->getCachedRoutesPath()).'/'.self::FILE;
    }

    /**
     * The plan of a resource class's public fields, in their order, read the first time the process asks.
     *
     * @param  class-string  $class  The resource class.
     * @return array<string, FieldPlan> By field name.
     */
    public function of(string $class): array
    {
        if (isset($this->plans[$class])) {
            return $this->plans[$class];
        }
        $compiled = $this->compiled[$class] ?? null;

        return $this->plans[$class] = is_array($compiled)
            ? array_map(static fn (mixed $plan): FieldPlan => FieldPlan::fromArray(is_array($plan) ? $plan : []), $compiled)
            : $this->read($class);
    }

    /**
     * The plans of the given classes, read from their code, as the compiled file holds them.
     *
     * @param  list<class-string>  $classes  The resource classes.
     * @return array<string, array<string, array<string, mixed>>> By class, then by field name.
     */
    public function compute(array $classes): array
    {
        $computed = [];
        foreach ($classes as $class) {
            $computed[$class] = array_map(static fn (FieldPlan $plan): array => $plan->toArray(), $this->read($class));
        }

        return $computed;
    }

    /**
     * Every resource class: each class under `app/Http/Resources`, the folder resources are written in,
     * and the page of a list ({@see Page}), in name order.
     *
     * @return list<class-string>
     */
    public static function resourceClasses(): array
    {
        $folder = dirname(__DIR__, 2).'/Http/Resources';
        $classes = [Page::class];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\Http\\Resources\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($folder) + 1, -4));
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);
            if (! $reflection->isAbstract() && ! $reflection->isEnum()) {
                $classes[] = $class;
            }
        }
        sort($classes);

        return $classes;
    }

    /**
     * The plan of a class's public fields read from its code: its marks and its doc types.
     *
     * @param  class-string  $class  The resource class.
     * @return array<string, FieldPlan> By field name.
     */
    private function read(string $class): array
    {
        $plans = [];
        foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic()) {
                $plans[$property->getName()] = FieldPlan::of($property, $this->types);
            }
        }

        return $plans;
    }
}
