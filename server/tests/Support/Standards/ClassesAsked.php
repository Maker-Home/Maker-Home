<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * The classes a parse rule asked about while it read one file: whether each exists, and through it what it
 * extends. A rule that asks so reads another file than its own, so {@see StandardsCache} keeps what it found
 * only while each of those files is as it was, and while a class that did not exist still does not.
 */
final class ClassesAsked
{
    /** @var array<string, true> Each class asked about, by name. */
    private array $asked = [];

    /**
     * Whether a class exists, noting that it was asked about.
     *
     * @param  string  $class  The class's name.
     *
     * @phpstan-assert-if-true class-string $class
     */
    public function exists(string $class): bool
    {
        $this->asked[ltrim($class, '\\')] = true;

        return class_exists($class);
    }

    /**
     * What the classes asked about so far rest on, and none asked about after it: for a class that exists,
     * the file of each class, interface and trait of its line under the repository's root and outside any
     * `vendor` folder, whose installed packages the cache's key holds by their lock files; for one that does
     * not, its name.
     *
     * @param  string  $root  The repository's root.
     * @return array{files: list<string>, absent: list<string>} The files from the root, and the classes that did not exist.
     */
    public function take(string $root): array
    {
        $files = [];
        $absent = [];
        foreach (array_keys($this->asked) as $class) {
            if (! class_exists($class)) {
                $absent[] = $class;

                continue;
            }
            $reflection = new \ReflectionClass($class);
            $line = [$reflection, ...array_values($reflection->getInterfaces())];
            for ($parent = $reflection->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
                $line[] = $parent;
            }
            foreach ($line as $member) {
                foreach ([$member, ...self::traitsOf($member)] as $part) {
                    $file = $part->getFileName();
                    if (is_string($file) && str_starts_with($file, $root.'/') && ! str_contains($file, '/vendor/')) {
                        $files[substr($file, strlen($root) + 1)] = true;
                    }
                }
            }
        }
        $this->asked = [];
        $files = array_keys($files);
        sort($files);
        sort($absent);

        return ['files' => $files, 'absent' => $absent];
    }

    /**
     * Every trait a class uses, and the traits those use, at any depth.
     *
     * @param  \ReflectionClass<object>  $class  The class.
     * @return list<\ReflectionClass<object>>
     */
    private static function traitsOf(\ReflectionClass $class): array
    {
        $traits = [];
        foreach ($class->getTraits() as $trait) {
            $traits[] = $trait;
            array_push($traits, ...self::traitsOf($trait));
        }

        return $traits;
    }
}
