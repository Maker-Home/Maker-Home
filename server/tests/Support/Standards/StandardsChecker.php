<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * The parse check of the coding standards (docs/codingStandards.md, Enforcement and review).
 * `tests/Unit/StandardsTest.php` runs it over the repository and `mh lint standards` runs that test.
 *
 * Every PHP file in the repository is parsed: each file ending `.php`, and each file with no suffix that
 * opens as PHP (`mh`, each app's `artisan`), in both Laravel apps, the proofs of concept and anywhere
 * else, but for what {@see SKIPPED} names, installed packages and any folder whose name begins with a
 * dot.
 *
 * The rules, by code:
 *
 * - `strictTypes`: every PHP file declares `strict_types=1` as its first statement. A Blade view
 *   (`*.blade.php`) is outside this rule, as it is outside the formatter's: it is a template that
 *   Laravel compiles, not a file of PHP. It is still parsed for the other rules.
 * - `phpdoc`, `paramType`, `returnType`: every function and method has a doc comment, a type on each
 *   parameter, and a return type (`__construct` and `__destruct` excepted). A test method and PHPUnit's
 *   lifecycle methods need no doc comment. A closure or an arrow function needs no doc comment either,
 *   but each of its parameters and its return are typed.
 * - `mixedType`: a parameter declared `mixed` has an `@param` line that gives its real type: one that,
 *   with a leading `?`, `null` and `mixed` taken out, still names something. Words alone are not a type.
 * - `constantType`: every class constant declares its type (an enum's cases are not constants).
 * - `override`: a method a trait supplies carries `#[\Override]` when, in a class that uses the trait, it
 *   replaces a method of that class's parent or implements one of its interfaces. The code checker asks
 *   for the attribute on every other method that replaces one, but it never looks inside a trait.
 * - `propertyType`: every property is typed. Where Laravel offers an attribute in place of a property a
 *   class would override ({@see StandardsVisitor::ATTRIBUTES}), the finding names the attribute to
 *   use. An untyped property is allowed only where a parent declares it untyped and there is no
 *   attribute, and its doc comment gives the type.
 * - `facade`, `helper`: Laravel's facades and helper functions only in wiring: `bootstrap/`, `config/`,
 *   `routes/`, migrations, service providers, Blade views, the tests and the entry points, in either app.
 *   The proofs of concept under `proofOfConceptsToTestFirst/` are entry points.
 * - `environment`: `env()` only in `config/`; `getenv()`, `putenv()`, `$_ENV` and `$_SERVER` only in
 *   `config/`, the test bootstrap and the entry points. Code takes what it needs by constructor.
 * - `modelQuery`: a model's static query methods only under `app/Services/`.
 * - `encryptedCast`: no `encrypted` cast, no `Crypt`, no `encrypt()` or `decrypt()` helper anywhere:
 *   stored data is encrypted with the keyring, which writes the key's version.
 * - `policy`: no policy class and no `Gate::define`, `Gate::policy` or `Gate::resource`: one permission
 *   function answers every question.
 * - `organizationWord`: none of the words held as hashes in {@see WORD_HASHES}: the organization's own
 *   words, its name and address. A word is added by adding the SHA-256 of its lower-case spelling. Words are split at every character that is not a letter or a digit, and at
 *   each capital, so a camelCase or PascalCase spelling is found too; and each two neighbouring words are
 *   also tried joined, so a listed word written with a capital or a mark inside it (`ProbeWord`,
 *   `probe_word`) is found as well; each is tried with a plural ending (`-s`, `-es`) taken off too.
 *   The hashes are plain SHA-256, so the list does not spell the words out but a reader who guesses a
 *   word can confirm it: it keeps them out of sight, not secret.
 * - `productName`: no product's name in a file under either app's `app/` (P3, INT-4): the names held as
 *   hashes in {@see PRODUCT_HASHES}, found as the organization's words are. The core names a capability
 *   and never a product, so a product's name is in its provider's folder, its settings and the documents.
 *   The list holds the payment companies' names and those of the chat, email and import products, but
 *   for two that are ordinary words the code uses as words: the register's company and the email
 *   product's company.
 * - `frontendReachesServer`: nothing under `referenceFrontend/` reaches into `server/`.
 * - `databaseDriver`: nothing under the server's `app/` or `providers/` but the audit path's own services
 *   (`app/Services/Audit/`) reaches the database driver: no `getPdo()`, `getRawPdo()`, `getReadPdo()`,
 *   `getRawReadPdo()`, `setPdo()` or `setReadPdo()`, no `new PDO`, `PDO::connect()` or `Pdo\Pgsql`, and no
 *   `pg_*()` function, since a statement sent that way never meets the write guard. The tests are exempt.
 */
final class StandardsChecker
{
    /** The SHA-256 of each of the organization's words, which must not appear. */
    public const array WORD_HASHES = [
        '6025862b2fda4a7d96bf1049f270eddb09ee347de9f02807d3c230a572fdf793',
        '064ccd9341af9faf9ad6c07b90ed4d27a75d041ca4a455b9205e227019bc8924',
        '9e265071956459fac61ad102112d165d7f3a6db028037cb70632fba5d3a81e06',
        'abe0ccdc1f6402ee65627d5f95700af1e5914d113f02db83567212fa036f54d2',
        '26da1548ae1645e0d446e46b7b85f8e9947f36bf23f6952b2fff8fe124f005af',
        '9c95695b470eb722bf708e608a9e2c35ddd310db076fe0cbd07ca3af9b92749f',
    ];

    /** The SHA-256 of each product's name that must not appear under either app's `app/`. */
    public const array PRODUCT_HASHES = [
        '2343accbe3e9f8c707beb0d6b05070aab15678cd9d6cc5fb077fbc23cc6831fa',
        'afe4d16f403a383f07814bbe04a5e7c5a7dc62ba5ce4040fc85514c29e0e88ae',
        '877c3aec832cd41012590679bdb84ebe25e5ebbd71b6b81722b48b129feb76ae',
        '7d3af7203e8d568a5b08c159c4c7e6f9db92f3c84e87d6625fa7e3854ca365d3',
        '6f237f0c9b6fb74ddec8466117375fe9d57a7b3565f6ce46c44889afb3dfdb66',
    ];

    /** The folders, from the repository's root, where no product's name may appear. */
    private const array PRODUCT_FREE = ['server/app/', 'referenceFrontend/app/'];

    /** The two Laravel apps, whose folders are classified alike. */
    private const array APPS = ['server/', 'referenceFrontend/'];

    /** Folders and files whose text is read for the words. */
    private const array TEXT_PLACES = ['server', 'referenceFrontend', 'dev', 'production', 'reader', 'tests', 'api', 'compose.yml', 'compose.override.yml', 'mh', '.gitignore'];

    /** Paths, from the repository's root, that are never read: installed packages and what runs leave. */
    private const array SKIPPED = ['server/vendor', 'referenceFrontend/vendor', 'server/storage', 'server/bootstrap/cache', 'server/tests/coverage', 'server/tests/testLog', 'referenceFrontend/storage', 'referenceFrontend/bootstrap/cache', 'dev/certificates', 'tests/e2e/node_modules'];

    /** The file names a text file may end with; anything else is not read for words. */
    private const array TEXT_SUFFIXES = ['.php', '.json', '.neon', '.xml', '.yml', '.yaml', '.sh', '.conf', '.ini', '.md', '.js', '.css', '.html', '.txt', 'Dockerfile', '.gitignore', '.template', 'mh', 'artisan'];

    /**
     * @param  string  $root  The repository's root.
     * @param  list<string>  $wordHashes  The SHA-256 of each word that must not appear: the organization's
     *                                    own, unless a test gives others.
     * @param  list<string>  $productHashes  The SHA-256 of each product's name that must not appear under an
     *                                       app's `app/`: {@see PRODUCT_HASHES}, unless a test gives others.
     */
    public function __construct(
        private readonly string $root,
        private readonly array $wordHashes = self::WORD_HASHES,
        private readonly array $productHashes = self::PRODUCT_HASHES,
    ) {}

    /**
     * Check the whole repository.
     *
     * @return list<Finding>
     */
    public function check(): array
    {
        $sources = [];
        foreach ($this->phpFiles() as $relative) {
            $sources[$relative] = (string) file_get_contents($this->root.'/'.$relative);
        }
        $findings = $this->checkSources($sources);
        foreach ($this->textFiles() as $relative) {
            array_push($findings, ...$this->checkText((string) file_get_contents($this->root.'/'.$relative), $relative));
        }

        return $findings;
    }

    /**
     * Check one PHP file's code against the parse rules.
     *
     * @param  string  $code  The file's contents.
     * @param  string  $relative  Its path from the repository's root, which decides what is wiring.
     * @return list<Finding>
     */
    public function checkPhp(string $code, string $relative): array
    {
        return $this->checkSources([$relative => $code]);
    }

    /**
     * Check several PHP files against the parse rules, the trait rule across all of them: a trait is
     * judged by every class among them that uses it.
     *
     * @param  array<string, string>  $sources  Each file's contents, by its path from the repository's root.
     * @return list<Finding>
     */
    public function checkSources(array $sources): array
    {
        $findings = [];
        $traits = [];
        $traitUsers = [];
        foreach ($sources as $relative => $code) {
            $relative = (string) $relative;
            try {
                $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
            } catch (Error $failure) {
                $findings[] = new Finding($relative, '-', 'parse', $failure->getMessage());

                continue;
            }
            $visitor = new StandardsVisitor($relative, $this->classifyPath($relative));
            $traverser = new NodeTraverser(new NameResolver, $visitor);
            $traverser->traverse($statements);
            if (! str_ends_with($relative, '.blade.php') && ! self::declaresStrictTypes($statements)) {
                $findings[] = new Finding($relative, '-', 'strictTypes', 'the file does not declare strict_types=1');
            }
            array_push($findings, ...$visitor->findings());
            $traits = [...$traits, ...$visitor->traits()];
            array_push($traitUsers, ...$visitor->traitUsers());
        }
        array_push($findings, ...self::traitOverrides($traits, $traitUsers));

        return $findings;
    }

    /**
     * Each method a trait supplies without `#[\Override]` where a class that uses the trait has a parent
     * or an interface that declares it. One finding per method, naming the first such class.
     *
     * @param  array<string, array{file: string, methods: array<string, bool>}>  $traits  The traits, by name.
     * @param  list<array{class: string, parent: ?string, interfaces: list<string>, traits: list<string>, methods: list<string>}>  $traitUsers  The classes that use one.
     * @return list<Finding>
     */
    private static function traitOverrides(array $traits, array $traitUsers): array
    {
        $findings = [];
        $reported = [];
        foreach ($traitUsers as $user) {
            foreach ($user['traits'] as $trait) {
                foreach ($traits[$trait]['methods'] ?? [] as $method => $carriesOverride) {
                    $replaced = $carriesOverride || $method === '__construct' || in_array($method, $user['methods'], true)
                        ? null : self::declarerOf($method, [$user['parent'], ...$user['interfaces']]);
                    if ($replaced === null || isset($reported[$trait.'::'.$method])) {
                        continue;
                    }
                    $reported[$trait.'::'.$method] = true;
                    $findings[] = new Finding(
                        $traits[$trait]['file'],
                        substr((string) strrchr('\\'.$trait, '\\'), 1).'::'.$method.'()',
                        'override',
                        'in '.$user['class'].' it replaces '.$replaced.'::'.$method.'(); it carries #[\Override]',
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * The first of a class's parent and interfaces that declares a method a child can replace.
     *
     * @param  string  $method  The method's name.
     * @param  list<?string>  $types  The parent, or null, and the interfaces.
     */
    private static function declarerOf(string $method, array $types): ?string
    {
        foreach ($types as $type) {
            if ($type === null || (! class_exists($type) && ! interface_exists($type) && ! enum_exists($type))) {
                continue;
            }
            $reflection = new \ReflectionClass($type);
            if ($reflection->hasMethod($method) && ! $reflection->getMethod($method)->isPrivate()) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Whether a file's top-level statements declare `strict_types=1`. A leading `#!` line is not a
     * statement of PHP's and is skipped.
     *
     * @param  array<Node\Stmt>  $statements  The parsed file.
     */
    private static function declaresStrictTypes(array $statements): bool
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Node\Stmt\InlineHTML && str_starts_with($statement->value, '#!')) {
                continue;
            }
            if (! $statement instanceof Node\Stmt\Declare_) {
                return false;
            }
            foreach ($statement->declares as $declare) {
                if ($declare->key->toString() === 'strict_types' && $declare->value instanceof Node\Scalar\Int_ && $declare->value->value === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check one file's text for the words, under an app's `app/` for the products' names, and under
     * `referenceFrontend/` for a reach into the server.
     *
     * @param  string  $text  The file's contents.
     * @param  string  $relative  Its path from the repository's root.
     * @return list<Finding>
     */
    public function checkText(string $text, string $relative): array
    {
        $findings = [];
        $lineNumber = 0;
        $productFree = array_filter(self::PRODUCT_FREE, static fn (string $folder): bool => str_starts_with($relative, $folder)) !== [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $lineNumber++;
            $words = self::words($line);
            foreach ($words as $index => $word) {
                $candidates = isset($words[$index + 1]) ? [$word, $word.$words[$index + 1]] : [$word];
                foreach (array_unique(array_merge(...array_map(self::spellings(...), $candidates))) as $candidate) {
                    $hash = hash('sha256', $candidate);
                    if (in_array($hash, $this->wordHashes, true)) {
                        $findings[] = new Finding($relative, 'line '.$lineNumber, 'organizationWord', 'a word on the list');
                    }
                    if ($productFree && in_array($hash, $this->productHashes, true)) {
                        $findings[] = new Finding($relative, 'line '.$lineNumber, 'productName', 'a product\'s name, which only its provider\'s folder holds');
                    }
                }
            }
            if (str_starts_with($relative, 'referenceFrontend/') && preg_match('#(\.\./)+server\b|/makerhome/server\b#', $line) === 1) {
                $findings[] = new Finding($relative, 'line '.$lineNumber, 'frontendReachesServer', 'a path into server/');
            }
        }

        return $findings;
    }

    /**
     * A word as written and with each plural ending it has taken off, `-s` and `-es`, so the plural of a
     * listed word is found. A word of three letters or fewer is only itself.
     *
     * @param  string  $word  The word, lower-case.
     * @return list<string>
     */
    private static function spellings(string $word): array
    {
        $spellings = [$word];
        if (strlen($word) > 3 && str_ends_with($word, 's')) {
            $spellings[] = substr($word, 0, -1);
            if (str_ends_with($word, 'es')) {
                $spellings[] = substr($word, 0, -2);
            }
        }

        return $spellings;
    }

    /**
     * The words of a line, lower-case, split at every character that is not a letter or a digit, and at
     * each capital.
     *
     * @param  string  $line  The text.
     * @return list<string>
     */
    public static function words(string $line): array
    {
        $spaced = (string) preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1 $2', $line);
        $words = [];
        foreach (preg_split('/[^A-Za-z0-9]+/', $spaced) ?: [] as $word) {
            if ($word !== '') {
                $words[] = strtolower($word);
            }
        }

        return $words;
    }

    /**
     * What kind of place a file is, for the rules that depend on it. Both Laravel apps are classified
     * alike, by the path inside the app.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    private function classifyPath(string $relative): PathKind
    {
        if ($relative === 'mh' || str_starts_with($relative, 'proofOfConceptsToTestFirst/')) {
            return PathKind::EntryPoint;
        }
        $inApp = null;
        foreach (self::APPS as $app) {
            if (str_starts_with($relative, $app)) {
                $inApp = substr($relative, strlen($app));
            }
        }
        if ($inApp === null) {
            return PathKind::Code;
        }
        if (str_starts_with($inApp, 'config/')) {
            return PathKind::Configuration;
        }
        if (in_array($inApp, ['artisan', 'public/index.php', 'tests/bootstrap.php', 'tests/TestRun.php'], true)
            || str_starts_with($inApp, 'bootstrap/')) {
            return PathKind::EntryPoint;
        }
        foreach (['routes/', 'database/migrations/', 'resources/views/', 'app/Providers/', 'tests/'] as $wiring) {
            if (str_starts_with($inApp, $wiring)) {
                return PathKind::Wiring;
            }
        }
        if (str_starts_with($inApp, 'app/Services/')) {
            return PathKind::Services;
        }

        return PathKind::Code;
    }

    /**
     * Every PHP file that is parsed, from the repository's root: each file ending `.php`, and each file
     * with no suffix whose first line is PHP's opening tag or a `#!` line that runs PHP.
     *
     * @return list<string>
     */
    private function phpFiles(): array
    {
        $files = [];
        foreach ($this->filesUnder('') as $relative) {
            if (str_ends_with($relative, '.php') || (! str_contains(basename($relative), '.') && $this->opensAsPhp($relative))) {
                $files[] = $relative;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Whether a file's first line opens PHP: `<?php`, or a `#!` line that names php.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    private function opensAsPhp(string $relative): bool
    {
        $handle = fopen($this->root.'/'.$relative, 'rb');
        if ($handle === false) {
            return false;
        }
        $first = (string) fgets($handle, 256);
        fclose($handle);

        return str_starts_with($first, '<?php') || preg_match('/^#!.*\bphp\b/', $first) === 1;
    }

    /**
     * Every file whose text is read for the words, from the repository's root.
     *
     * @return list<string>
     */
    private function textFiles(): array
    {
        $files = [];
        foreach (self::TEXT_PLACES as $place) {
            $candidates = is_file($this->root.'/'.$place) ? [$place] : $this->filesUnder($place);
            foreach ($candidates as $relative) {
                foreach (self::TEXT_SUFFIXES as $suffix) {
                    if (str_ends_with($relative, $suffix)) {
                        $files[] = $relative;
                        break;
                    }
                }
            }
        }
        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * Every file under a folder, skipping what is never read, every `vendor` and `node_modules` folder and
     * any folder whose name begins with a dot.
     *
     * @param  string  $folder  The folder, from the repository's root; empty for the root itself.
     * @return list<string> Paths from the repository's root.
     */
    private function filesUnder(string $folder): array
    {
        $path = $folder === '' ? $this->root : $this->root.'/'.$folder;
        if (! is_dir($path)) {
            return [];
        }
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            function (\SplFileInfo $entry): bool {
                $relative = substr($entry->getPathname(), strlen($this->root) + 1);
                if ($entry->isDir() && (str_starts_with($entry->getFilename(), '.') || in_array($entry->getFilename(), ['vendor', 'node_modules'], true))) {
                    return false;
                }
                foreach (self::SKIPPED as $skipped) {
                    if ($relative === $skipped || str_starts_with($relative, $skipped.'/')) {
                        return false;
                    }
                }

                return true;
            },
        ));
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isFile()) {
                $files[] = substr($entry->getPathname(), strlen($this->root) + 1);
            }
        }

        return $files;
    }
}
