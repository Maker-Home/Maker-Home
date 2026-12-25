<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

use App\Enums\Catalogue\Verb;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * The parse check of the coding standards (docs/codingStandards.md, Enforcement and review).
 * `tests/Unit/StandardsTest.php` runs it over the repository and `mh lint standards` runs that test.
 *
 * Every PHP file in the repository is parsed: each file ending `.php`, and each file with no suffix that opens as PHP
 * (`mh`, each app's `artisan`), in both Laravel apps and anywhere else, but for what {@see SKIPPED} names, installed
 * packages and any folder whose name begins with a dot. What it found in each file is kept under
 * `storage/framework/cache/standards/`, so a run parses only the files that changed, the rules across files still
 * running over every file, and a change to the checker's own code empties the cache ({@see StandardsCache}).
 *
 * The rules, by code:
 *
 * - `strictTypes`: every PHP file declares `strict_types=1` as its first statement. A Blade view (`*.blade.php`) is
 * outside this rule, as it is outside the formatter's: it is a template that Laravel compiles, not a file of PHP. It is
 * still parsed for the other rules. - `phpdoc`, `paramType`, `returnType`: every function and method has a doc comment,
 * a type on each parameter, and a return type (`__construct` and `__destruct` excepted). A test method and PHPUnit's
 * lifecycle methods need no doc comment. A closure or an arrow function needs no doc comment either, but each of its
 * parameters and its return are typed. - `mixedType`: a parameter declared `mixed` has an `@param` line that gives its
 * real type: one that, with a leading `?`, `null` and `mixed` taken out, still names something. Words alone are not a
 * type. - `constantType`: every class constant declares its type (an enum's cases are not constants). - `override`: a
 * method a trait supplies carries `#[\Override]` when, in a class that uses the trait, it replaces a method of that
 * class's parent or implements one of its PHP interfaces. The code checker asks for the attribute on every other method
 * that replaces one, but it never looks inside a trait. - `propertyType`: every property is typed. Where Laravel offers
 * an attribute in place of a property a class would override ({@see StandardsVisitor::ATTRIBUTES}), the finding names
 * the attribute to use. An untyped property is allowed only where a parent declares it untyped and there is no
 * attribute, and its doc comment gives the type. - `facade`, `helper`: Laravel's facades and helper functions only in
 * wiring: `bootstrap/`, `config/`, `routes/`, migrations, service providers, Blade views, the tests and the entry
 * points, in either app. - `environment`: `env()` only in `config/`; `getenv()`, `putenv()`, `$_ENV` and `$_SERVER`
 * only in `config/`, the test bootstrap and the entry points. Code takes what it needs by constructor. - `modelQuery`:
 * a model's static query methods only under `app/Services/`. - `encryptedCast`: no `encrypted` cast, no `Crypt`, no
 * `encrypt()` or `decrypt()` helper anywhere: stored data is encrypted with the keyring, which writes the key's
 * version. - `policy`: no policy class and no `Gate::define`, `Gate::policy` or `Gate::resource`: one permission
 * function answers every question. - `organizationWord`: none of the words held as hashes in {@see WORD_HASHES}: the
 * organization's own words, its name and address. A word is added by adding the SHA-256 of its lower-case spelling.
 * Words are split at every character that is not a letter or a digit, and at each capital, so a camelCase or PascalCase
 * spelling is found too; and each two neighbouring words are also tried joined, so a listed word written with a capital
 * or a mark inside it (`ProbeWord`, `probe_word`) is found as well; each is tried with a plural ending (`-s`, `-es`)
 * taken off too. The hashes are plain SHA-256, so the list does not spell the words out but a reader who guesses a word
 * can confirm it: it keeps them out of sight, not secret. One file is left out of this rule alone, {@see
 * ORGANIZATION_WORDS_HOME}, the one place the sample set's words are kept. - `productName`: no product's name in a file
 * under either app's `app/`, `routes/`, `resources/views/` or `public/assets/`, or the server's `database/fixtures/`
 * (P3, INT-4): the names held as hashes in {@see PRODUCT_HASHES}, found as the organization's words are. The core names
 * a capability and never a product, so a product's name is in its plugin's folder, its settings, the tests and the
 * documents. The list holds the payment companies' names and those of the chat, email and import products. A name that
 * is also an ordinary word, which the code uses as a word in its prose, is held in {@see PRODUCT_WORD_HASHES} and found
 * only where code could branch on it: a string literal that is exactly it, a name of PHP's (a class, a namespace's
 * segment, a function, a variable, a property) that is exactly it, and in a script or a view a quoted text that is
 * exactly it. So the register's company's name is found as a value and not as the shape it also names. The email
 * product's company is left out, since a library the code uses carries its name. - `catalogueEntry`: only an enum whose
 * namespace is `App\Enums\Catalogue` implements `App\Contracts\CatalogueEntryInPath`, and no PHP interface extends it:
 * the step that asks about a path's records passes over whatever carries it, which is right for an entry of a fixed
 * catalogue alone. - `frontendReachesServer`: nothing under `referenceFrontend/` reaches into `server/`. - `oldWord`:
 * no line holds an old word ({@see OldWordAllowlist::WORDS}), in any case, where {@see OldWordAllowlist} does not allow
 * it: the installable folder that connects an outside system is a plugin, and what needs a person is a task on a task
 * list; each word stands only as the framework's, the libraries' and the job queue's own. The migrations, lock files,
 * the documents and the sweep's own record are not read for them, and a comment line is not read for queue. -
 * `typeWord`: no line holds the old word for a type ({@see TypeWordAllowlist::WORD}), in any case, where {@see
 * TypeWordAllowlist} does not allow it: the word is type. The migrations, lock files, the documents, the reader and
 * what was written under the old word on purpose are not read for it. - `commentHistory`: no comment says what was: no
 * line of a comment holds one of the words of {@see CommentHistoryAllowlist::WORDS}, in any case, where {@see
 * CommentHistoryAllowlist} does not allow it. It reads the comments alone of every PHP file, Blade template and Go
 * file, and not a string, a test's name or a sentence a person reads. The folders whose comments are still to be read,
 * the migrations, lock files, the copied libraries, a license, the Arduino sketch and the documents are not read. -
 * `citationForm`: a citation is the bare id (docs/codingStandards.md, Comments, documentation and voice): no line of a
 * text file holds a path to a design document or a workflows document under `docs/` ({@see CITATION_BY_PATH}), with or
 * without backticks around it and whatever follows it. Neither is a file of the repository: a requirement, a principle
 * or a workflow is cited by its id (`ACC-8`, `P6`, `W-33`), and `docs/README.md` says which file holds each. The rule's
 * own test ({@see CITATION_FORM_SAMPLES}) is not read, since its samples hold the form. - `waiverWord`: no line holds
 * the word {@see WaiverWordAllowlist::WORD}, in any case, where {@see WaiverWordAllowlist} does not allow it: nothing
 * is named for one agreement. The contract, the server's code, routes, configuration, fixtures and tests, the
 * frontend's code, routes, views and tests, and the browser tests are read; a comment line, the migrations, the sample
 * set's own fixtures and the documents are not. - `reauthenticationWord`: no line holds the old word for a
 * reauthentication ({@see ReauthenticationWordAllowlist::WORD}), in any case, where {@see
 * ReauthenticationWordAllowlist} does not allow it: a person proving again who they are is a reauthentication. The
 * migrations, lock files, the documents, the reader, the plugins and what names the old word on purpose are not read
 * for it. - `databaseDriver`: nothing under the server's `app/` or `plugins/` but the audit path's own services
 * (`app/Services/Audit/`) reaches the database driver: no `getPdo()`, `getRawPdo()`, `getReadPdo()`, `getRawReadPdo()`,
 * `setPdo()` or `setReadPdo()`, no `new PDO`, `PDO::connect()` or `Pdo\Pgsql`, and no `pg_*()` function, since a
 * statement sent that way never meets the write guard. The tests are exempt. - `rosterTypeKey`: nothing under the
 * server's `app/`, `plugins/` or `database/fixtures/` compares a roster type's key with a literal: no `===`, `!==`,
 * `==` or `!=` between an expression that names a roster type and a quoted string or a constant of the roster types, no
 * `match` or `switch` on one, no `in_array()` or `array_search()` of one, and no query's `where` on its column. No rule
 * of the server branches on a key, so no type is special. `new RosterType(...)`, which declares a type with its key, is
 * written in a service provider alone. The tests are exempt. - `scopeTest`: nothing under the server's `app/`,
 * `plugins/` or `database/fixtures/` but the scope step and `TokenChoice` asks `CheckScope::admits()` (API-18, API-24):
 * a service that offers or gives what an operation would ask asks `TokenChoice::admits()`, which reads a narrowed
 * personal token's choice too, so no scope test leaves the choice out. The tests are exempt. - `keptConnection`: no
 * class under the server's `app/` keeps a database connection in a property, a promoted parameter of its constructor
 * included: no property typed `ConnectionInterface`, `Connection` or a connection class that extends it. It keeps a
 * `ConnectionResolverInterface` and asks it for the connection at each call, since one instance can outlive the
 * connection it was given when the process moves to another database. A connection given as a method's argument is not
 * kept and is allowed. - `cursorPaginate`: no PHP file but the two pagers, `CursorPager` and `SectionPager` ({@see
 * PAGERS}), calls `cursorPaginate()` (API-5): every filter a list offers and every cut of a list to its caller is in
 * the query the pager is given, so nothing reads a page of rows and keeps some of them. - `cursor`: no PHP file under
 * the server's `app/` or `plugins/` but those of the shared pagers in `app/Support/Api` ({@see SHARED_PAGERS}) names
 * `Illuminate\Pagination\Cursor` or, where it names `CursorPager`, calls a method named `seal()` or `open()` on
 * anything but itself (API-5): every list pages by a shared pager, which alone builds, opens and reads a cursor. The
 * tests are exempt. - `listCursors`: where a file under the server's `app/` or `plugins/` but the shared pagers builds
 * an object from a page's `nextCursor`, the argument after it is the same page's `previousCursor`, and a
 * `previousCursor` is passed only there (API-5): a list answer's two cursors are read from one page, so no list answers
 * another's cursor back, or none. The tests, a plugin's own included, are exempt. - `verbName`: every case of the
 * catalogue of verbs, `App\Enums\Catalogue\Verb`, keeps the rule of a verb's name ({@see VerbNames}): lowerCamelCase,
 * none of the prepositions as a word of its own but in the three it names, and no standard method's word first. -
 * `contractMethodName`: a public method of a PHP interface under `server/app/Contracts/` never begins with a
 * preposition or a bare participle ({@see ContractMethodNames}). - `moneyArithmetic`: arithmetic on money is `Money`'s
 * (docs/codingStandards.md, Database and data). It reads the code of both apps and the plugins, the tests apart, but
 * for the ground and the formatters ({@see MoneyArithmeticAllowlist::GROUND}), and finds three things. By what it
 * touches, anywhere: a `*`, `/` or `%`, or a call of `intdiv`, `round`, `floor`, `ceil`, `fdiv` or `number_format`,
 * with an operand that reads a property named `amount`. By what it makes, anywhere: `new Money(` whose first argument
 * holds an arithmetic operator, and a `+` or `-` beside `->amount->amount`. By where it is, in the money parts ({@see
 * MoneyArithmeticAllowlist::PARTS}): any division, remainder or rounding call. A division in a money part that is not
 * of money is passed by its function's name, each with its reason ({@see MoneyArithmeticAllowlist::NOT_MONEY}). A sum
 * of integer columns is no finding. - `stoppedClock`: a test never returns to the machine's own time. The base of the
 * tests that boot the server, `Tests\TestCase`, overrides `travelBack()` to return to the moment the test began, the
 * clock stopped there, and takes that moment before its own set-up, so a base case that stops the clock before
 * `parent::setUp()` is returned to its moment. A test that calls `travelBack()`, where its class or a base case of it
 * leaves the clock stopped at the end of its `setUp()` after `parent::setUp()`, finds `travelBack()` overridden in that
 * class or below it, to return to that class's moment.
 *
 * @phpstan-import-type Facts from StandardsCache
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

    /**
     * The one file, from the repository's root, that holds the organization's words: the sample set of a
     * development site, styled after the organization by the project lead's decision. Only the
     * organization's words are allowed there; every other rule reads it as any file.
     */
    private const string ORGANIZATION_WORDS_HOME = 'server/database/fixtures/Samples/SampleSetWords.php';

    /** The SHA-256 of each product's name that must not appear under either app's `app/`. */
    public const array PRODUCT_HASHES = [
        '2343accbe3e9f8c707beb0d6b05070aab15678cd9d6cc5fb077fbc23cc6831fa',
        'afe4d16f403a383f07814bbe04a5e7c5a7dc62ba5ce4040fc85514c29e0e88ae',
        '877c3aec832cd41012590679bdb84ebe25e5ebbd71b6b81722b48b129feb76ae',
        '7d3af7203e8d568a5b08c159c4c7e6f9db92f3c84e87d6625fa7e3854ca365d3',
        '6f237f0c9b6fb74ddec8466117375fe9d57a7b3565f6ce46c44889afb3dfdb66',
    ];

    /**
     * The SHA-256 of each product's name that is also an ordinary word, found only as a whole value or a
     * whole name in the folders of {@see PRODUCT_FREE}.
     */
    public const array PRODUCT_WORD_HASHES = [
        '4ba3e8e3765f2970eb37fae535353dd623d40a0507848c3c1dd240a5a7eb995e',
    ];

    /**
     * The folders, from the repository's root, where no product's name may appear: each app's code, its
     * routes, its views, its scripts and the server's fixtures. A plugin's folder, the configuration of
     * the sandboxes and the tests are left out, since each names its products, and so are the migrations,
     * since one that ran is never edited and its header may say which plugin's call it was for.
     */
    private const array PRODUCT_FREE = [
        'server/app/', 'server/routes/', 'server/resources/views/', 'server/database/fixtures/', 'server/public/assets/',
        'referenceFrontend/app/', 'referenceFrontend/routes/', 'referenceFrontend/resources/views/', 'referenceFrontend/public/assets/',
    ];

    /** The file, from the repository's root, of the catalogue of verbs. */
    private const string VERBS_HOME = 'server/app/Enums/Catalogue/Verb.php';

    /** The files, from the repository's root, of the two pagers, which alone call `cursorPaginate()`. */
    private const array PAGERS = ['server/app/Support/Api/CursorPager.php', 'server/app/Support/Api/SectionPager.php'];

    /** The folder of the shared pagers, the one place a cursor is made, opened or read. */
    private const string SHARED_PAGERS = 'server/app/Support/Api/';

    /** The two Laravel apps, whose folders are classified alike. */
    private const array APPS = ['server/', 'referenceFrontend/'];

    /** The folder, from the repository's root, of what the last run found in each file ({@see StandardsCache}). */
    private const string CACHE_FOLDER = 'server/storage/framework/cache/standards';

    /** Folders and files whose text is read for the words. */
    private const array TEXT_PLACES = ['server', 'referenceFrontend', 'dev', 'production', 'referenceReader', 'tests', 'api', 'compose.yml', 'compose.override.yml', 'mh', '.gitignore'];

    /** A path to a design document or a workflows document under `docs/`, which the rule `citationForm` finds. */
    private const string CITATION_BY_PATH = '/docs\/(?:design|workflows)\.md/';

    /** The one file whose lines hold the form on purpose: the samples of the rule `citationForm`'s own test. */
    private const string CITATION_FORM_SAMPLES = 'server/tests/Unit/CitationFormRuleTest.php';

    /** Paths, from the repository's root, that are never read: installed packages and what runs leave. */
    private const array SKIPPED = ['server/vendor', 'referenceFrontend/vendor', 'server/storage', 'server/bootstrap/cache', 'server/tests/coverage', 'server/tests/testLog', 'referenceFrontend/storage', 'referenceFrontend/bootstrap/cache', 'dev/certificates', 'tests/e2e/node_modules', 'tests/e2e/runs', 'tests/e2e/report', 'tests/e2e/serverLog', 'tests/e2e/frontendLog', 'referenceFrontend/tests/coverage', 'referenceFrontend/tests/testLog'];

    /** The file names a text file may end with; anything else is not read for words. */
    private const array TEXT_SUFFIXES = ['.php', '.json', '.neon', '.xml', '.yml', '.yaml', '.sh', '.conf', '.ini', '.md', '.js', '.css', '.html', '.txt', '.go', 'Dockerfile', '.gitignore', '.template', 'mh', 'artisan'];

    /**
     * @param  string  $root  The repository's root.
     * @param  list<string>  $wordHashes  The SHA-256 of each word that must not appear: the organization's
     *                                    own, unless a test gives others.
     * @param  list<string>  $productHashes  The SHA-256 of each product's name that must not appear under an
     *                                       app's `app/`: {@see PRODUCT_HASHES}, unless a test gives others.
     * @param  list<string>  $productWordHashes  The SHA-256 of each product's name that is also a word:
     *                                           {@see PRODUCT_WORD_HASHES}, unless a test gives others.
     */
    public function __construct(
        private readonly string $root,
        private readonly array $wordHashes = self::WORD_HASHES,
        private readonly array $productHashes = self::PRODUCT_HASHES,
        private readonly array $productWordHashes = self::PRODUCT_WORD_HASHES,
    ) {}

    /**
     * Check the whole repository. What each file was found to hold is kept in {@see StandardsCache}, so a
     * file that is as it was when last read is not parsed again; the rules across files still run over every
     * file's facts.
     *
     * @return list<Finding>
     */
    public function check(): array
    {
        $cache = StandardsCache::open($this->root.'/'.self::CACHE_FOLDER, $this->cacheKey(), $this->root);
        $contents = [];
        $hashes = [];
        foreach ($this->phpFiles() as $relative) {
            $contents[$relative] = (string) file_get_contents($this->root.'/'.$relative);
            $hashes[$relative] = StandardsCache::hash($contents[$relative]);
        }
        $details = [];
        foreach ($contents as $relative => $code) {
            $relative = (string) $relative;
            $details[] = $cache->php($relative, $hashes[$relative], $hashes) ?? $this->readAndKeepDetails($cache, $relative, $code, $hashes);
        }
        $findings = [...$this->acrossFiles($details), ...self::verbFindings(array_map(static fn (Verb $verb): string => $verb->value, Verb::cases()))];
        foreach ($this->textFiles() as $relative) {
            $text = $contents[$relative] ?? (string) file_get_contents($this->root.'/'.$relative);
            $hash = $hashes[$relative] ?? StandardsCache::hash($text);
            $found = $cache->text($relative, $hash);
            if ($found === null) {
                $found = $this->checkText($text, $relative);
                $cache->keepText($relative, $hash, $found);
            }
            array_push($findings, ...$found);
        }
        $cache->save();

        return $findings;
    }

    /**
     * What one PHP file holds, kept in the cache with what the rules read for it beyond the file.
     *
     * @param  StandardsCache  $cache  The cache.
     * @param  string  $relative  The file's path from the repository's root.
     * @param  string  $code  Its contents.
     * @param  array<string, string>  $hashes  The hash of each PHP file read this run, by its path.
     * @return Facts
     */
    private function readAndKeepDetails(StandardsCache $cache, string $relative, string $code, array $hashes): array
    {
        $asked = new ClassesAsked;
        $details = $this->getDetails($relative, $code, $asked);
        $cache->keepPhp($relative, $hashes[$relative], $hashes, $details, $asked->take($this->root));

        return $details;
    }

    /**
     * What the whole cache is good for: the checker's own source files, the lock files of the packages the
     * rules ask about, PHP's version and the lists of words this checker was given. Any change to one of them
     * is a change to what a rule may find, and leaves nothing of the cache to answer from.
     */
    private function cacheKey(): string
    {
        $parts = [PHP_VERSION, serialize([$this->wordHashes, $this->productHashes, $this->productWordHashes])];
        $sources = glob(__DIR__.'/*.php') ?: [];
        sort($sources);
        foreach ([...$sources, $this->root.'/server/composer.lock', $this->root.'/referenceFrontend/composer.lock'] as $file) {
            $parts[] = basename($file).':'.StandardsCache::hash((string) @file_get_contents($file));
        }

        return StandardsCache::hash(implode("\n", $parts));
    }

    /**
     * Each verb of the catalogue whose name breaks the rule of a verb's name.
     *
     * @param  list<string>  $verbs  The verbs.
     * @return list<Finding>
     */
    public static function verbFindings(array $verbs): array
    {
        $findings = [];
        foreach ($verbs as $verb) {
            foreach (VerbNames::problems($verb) as $problem) {
                $findings[] = new Finding(self::VERBS_HOME, $verb, 'verbName', $problem);
            }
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
        $details = [];
        $asked = new ClassesAsked;
        foreach ($sources as $relative => $code) {
            $details[] = $this->getDetails((string) $relative, $code, $asked);
        }

        return $this->acrossFiles($details);
    }

    /**
     * Every file's own findings, in the order given, then those of the rules across files: the trait rule and
     * the clock rule, over every file's facts.
     *
     * @param  list<Facts>  $details  What each file holds.
     * @return list<Finding>
     */
    private function acrossFiles(array $details): array
    {
        $findings = [];
        $traits = [];
        $traitUsers = [];
        $clocks = [];
        foreach ($details as $file) {
            array_push($findings, ...$file['findings']);
            $clocks = [...$clocks, ...$file['clocks']];
            $traits = [...$traits, ...$file['traits']];
            array_push($traitUsers, ...$file['traitUsers']);
        }
        array_push($findings, ...self::traitOverrides($traits, $traitUsers), ...self::stoppedClocks($clocks));

        return $findings;
    }

    /**
     * What one PHP file holds: its own findings, and the facts the rules across files take from it.
     *
     * @param  string  $relative  The file's path from the repository's root, which decides what is wiring.
     * @param  string  $code  Its contents.
     * @param  ClassesAsked  $asked  Where each class a rule asks about is noted.
     * @return Facts
     */
    private function getDetails(string $relative, string $code, ClassesAsked $asked): array
    {
        $findings = [];
        try {
            $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        } catch (Error $failure) {
            return ['findings' => [new Finding($relative, '-', 'parse', $failure->getMessage())], 'traits' => [], 'traitUsers' => [], 'clocks' => []];
        }
        $visitor = new StandardsVisitor($relative, $this->classifyPath($relative), $asked);
        $traverser = new NodeTraverser(new NameResolver, $visitor);
        $traverser->traverse($statements);
        if (! str_ends_with($relative, '.blade.php') && ! self::declaresStrictTypes($statements)) {
            $findings[] = new Finding($relative, '-', 'strictTypes', 'the file does not declare strict_types=1');
        }
        array_push($findings, ...$visitor->findings());
        if (self::isProductFree($relative)) {
            array_push($findings, ...$this->productWordsInCode($statements, $relative));
        }
        if (str_starts_with($relative, 'server/app/')) {
            array_push($findings, ...self::keptConnections($statements, $relative, $asked));
        }
        if (! in_array($relative, self::PAGERS, true)) {
            array_push($findings, ...self::cursorPaginations($statements, $relative));
        }
        if (ContractMethodNames::reads($relative)) {
            array_push($findings, ...self::contractMethodNames($statements, $relative));
        }
        if (MoneyArithmeticAllowlist::reads($relative)) {
            array_push($findings, ...self::moneyArithmetic($statements, $relative));
        }
        if ((str_starts_with($relative, 'server/app/') || str_starts_with($relative, 'server/plugins/')) && ! str_starts_with($relative, self::SHARED_PAGERS)) {
            array_push($findings, ...self::cursors($statements, $relative));
            if (! str_contains($relative, '/Tests/')) {
                array_push($findings, ...self::listCursors($statements, $relative));
            }
        }

        return [
            'findings' => $findings,
            'traits' => $visitor->traits(),
            'traitUsers' => $visitor->traitUsers(),
            'clocks' => str_starts_with($relative, 'server/tests/') ? self::getClockDetails($statements, $relative) : [],
        ];
    }

    /**
     * Each public method of a PHP interface whose name breaks the rule of a contract method's name.
     *
     * @param  array<Node\Stmt>  $statements  The parsed file, its names resolved.
     * @param  string  $relative  The file's path from the repository's root.
     * @return list<Finding>
     */
    private static function contractMethodNames(array $statements, string $relative): array
    {
        $findings = [];
        foreach ((new NodeFinder)->findInstanceOf($statements, Node\Stmt\Interface_::class) as $interface) {
            foreach ($interface->getMethods() as $method) {
                $problem = $method->isPublic() ? ContractMethodNames::problem($method->name->toString()) : null;
                if ($problem !== null) {
                    $findings[] = new Finding($relative, $method->name->toString(), 'contractMethodName', $problem);
                }
            }
        }

        return $findings;
    }

    /**
     * Each method a trait supplies without `#[\Override]` where a class that uses the trait has a parent
     * or a PHP interface that declares it. One finding per method, naming the first such class.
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
     * The first of a class's parent and PHP interfaces that declares a method a child can replace.
     *
     * @param  string  $method  The method's name.
     * @param  list<?string>  $types  The parent, or null, and the PHP interfaces.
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
        $productFree = self::isProductFree($relative);
        $quotedValues = $productFree && (! str_ends_with($relative, '.php') || str_ends_with($relative, '.blade.php'));
        $readsOldWord = OldWordAllowlist::reads($relative);
        $readsTypeWord = TypeWordAllowlist::reads($relative);
        $readsReauthenticationWord = ReauthenticationWordAllowlist::reads($relative);
        $readsWaiverWord = WaiverWordAllowlist::reads($relative);
        $comments = CommentHistoryAllowlist::reads($relative) ? CommentHistoryAllowlist::commentsIn($text, $relative) : [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $lineNumber++;
            if ($quotedValues && preg_match_all('/(["\'`])([^"\'`\r\n]{1,64})\1/', $line, $quoted) > 0) {
                foreach ($quoted[2] as $value) {
                    if ($this->isProductWord($value)) {
                        $findings[] = new Finding($relative, 'line '.$lineNumber, 'productName', 'a product\'s name as a value, which only its plugin\'s folder holds');
                    }
                }
            }
            $words = self::words($line);
            foreach ($words as $index => $word) {
                $candidates = isset($words[$index + 1]) ? [$word, $word.$words[$index + 1]] : [$word];
                foreach (array_unique(array_merge(...array_map(self::spellings(...), $candidates))) as $candidate) {
                    $hash = hash('sha256', $candidate);
                    if (in_array($hash, $this->wordHashes, true) && $relative !== self::ORGANIZATION_WORDS_HOME) {
                        $findings[] = new Finding($relative, 'line '.$lineNumber, 'organizationWord', 'a word on the list');
                    }
                    if ($productFree && in_array($hash, $this->productHashes, true)) {
                        $findings[] = new Finding($relative, 'line '.$lineNumber, 'productName', 'a product\'s name, which only its plugin\'s folder holds');
                    }
                }
            }
            $oldWord = $readsOldWord ? OldWordAllowlist::oldWordIn($line, $relative) : null;
            if ($oldWord !== null) {
                $findings[] = new Finding($relative, 'line '.$lineNumber, 'oldWord', OldWordAllowlist::WORDS[$oldWord]);
            }
            if ($readsTypeWord && TypeWordAllowlist::holdsTheOldWord($line)) {
                $findings[] = new Finding($relative, 'line '.$lineNumber, 'typeWord', 'the old word for a type, which is no word of this project: type');
            }
            if ($readsWaiverWord && WaiverWordAllowlist::holdsTheOldWord($line, $relative)) {
                $findings[] = new Finding($relative, 'line '.$lineNumber, 'waiverWord', 'a name or word for one agreement as the waiver, which nothing is named for: say agreement, or what is left to sign');
            }
            if (isset($comments[$lineNumber]) && CommentHistoryAllowlist::holdsHistory($comments[$lineNumber])) {
                $findings[] = new Finding($relative, 'line '.$lineNumber, 'commentHistory', 'a comment that says what was, which only the code as it stands is for');
            }
            if ($relative !== self::CITATION_FORM_SAMPLES && preg_match(self::CITATION_BY_PATH, $line) === 1) {
                $findings[] = new Finding($relative, 'line '.$lineNumber, 'citationForm', 'a path to a design or a workflows document, where a citation is the bare id and docs/README.md says which file holds it');
            }
            if ($readsReauthenticationWord && ReauthenticationWordAllowlist::holdsTheOldWord($line)) {
                $findings[] = new Finding($relative, 'line '.$lineNumber, 'reauthenticationWord', 'the old word for a reauthentication, which is no word of this project: reauthentication');
            }
            if (str_starts_with($relative, 'referenceFrontend/') && preg_match('#(\.\./)+server\b|/makerhome/server\b#', $line) === 1) {
                $findings[] = new Finding($relative, 'line '.$lineNumber, 'frontendReachesServer', 'a path into server/');
            }
        }

        return $findings;
    }

    /**
     * Whether a path is in a folder where no product's name may appear.
     *
     * @param  string  $relative  The path from the repository's root.
     */
    private static function isProductFree(string $relative): bool
    {
        return array_filter(self::PRODUCT_FREE, static fn (string $folder): bool => str_starts_with($relative, $folder)) !== [];
    }

    /**
     * Whether a whole value or a whole name is a product's name that is also a word, whatever its case.
     *
     * @param  string  $value  The value or the name.
     */
    private function isProductWord(string $value): bool
    {
        return in_array(hash('sha256', strtolower(trim($value))), $this->productWordHashes, true);
    }

    /**
     * Each string literal and each name in a file's code that is exactly a product's name that is also a
     * word: what the code could branch on.
     *
     * @param  array<Node>  $statements  The parsed file.
     * @param  string  $relative  Its path from the repository's root.
     * @return list<Finding>
     */
    private function productWordsInCode(array $statements, string $relative): array
    {
        $findings = [];
        foreach ((new NodeFinder)->find($statements, static fn (Node $node): bool => $node instanceof Node\Scalar\String_ || $node instanceof Node\Identifier || $node instanceof Node\Name || ($node instanceof Node\Expr\Variable && is_string($node->name))) as $node) {
            $values = match (true) {
                $node instanceof Node\Scalar\String_ => [$node->value],
                $node instanceof Node\Identifier => [$node->name],
                $node instanceof Node\Name => $node->getParts(),
                $node instanceof Node\Expr\Variable && is_string($node->name) => [$node->name],
                default => [],
            };
            foreach ($values as $value) {
                if ($this->isProductWord($value)) {
                    $findings[] = new Finding($relative, 'line '.$node->getStartLine(), 'productName', 'a product\'s name as a value or a name, which only its plugin\'s folder holds');
                }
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
     * What type of place a file is, for the rules that depend on it. Both Laravel apps are classified
     * alike, by the path inside the app.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    private function classifyPath(string $relative): PathType
    {
        if ($relative === 'mh') {
            return PathType::EntryPoint;
        }
        $inApp = null;
        foreach (self::APPS as $app) {
            if (str_starts_with($relative, $app)) {
                $inApp = substr($relative, strlen($app));
            }
        }
        if ($inApp === null) {
            return PathType::Code;
        }
        if (str_starts_with($inApp, 'config/')) {
            return PathType::Configuration;
        }
        if (in_array($inApp, ['artisan', 'public/index.php', 'tests/bootstrap.php', 'tests/TestRun.php'], true)
            || str_starts_with($inApp, 'bootstrap/')) {
            return PathType::EntryPoint;
        }
        foreach (['routes/', 'database/migrations/', 'resources/views/', 'app/Providers/', 'tests/'] as $wiring) {
            if (str_starts_with($inApp, $wiring)) {
                return PathType::Wiring;
            }
        }
        if (str_starts_with($inApp, 'app/Services/')) {
            return PathType::Services;
        }

        return PathType::Code;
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

    /**
     * Each call of `cursorPaginate()`, on an object or a class: the rule `cursorPaginate`.
     *
     * @param  array<Node\Stmt>  $statements  The parsed file.
     * @param  string  $relative  Its path from the repository's root.
     * @return list<Finding>
     */
    private static function cursorPaginations(array $statements, string $relative): array
    {
        $findings = [];
        $calls = (new NodeFinder)->find($statements, static fn (Node $node): bool => ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall)
            && $node->name instanceof Node\Identifier && strtolower($node->name->toString()) === 'cursorpaginate');
        foreach ($calls as $call) {
            $findings[] = new Finding($relative, 'line '.$call->getStartLine(), 'cursorPaginate', 'calls cursorPaginate(); a list is paged by CursorPager or SectionPager, with every filter and every cut to its caller in the query it is given');
        }

        return $findings;
    }

    /**
     * Each place a file outside the shared pagers builds, opens or reads a cursor: a name of the
     * framework's cursor, and, in a file that names the cursor pager, a call of a method named `seal` or
     * `open` on anything but itself: the rule `cursor`.
     *
     * @param  array<Node\Stmt>  $statements  The parsed file, its names resolved.
     * @param  string  $relative  Its path from the repository's root.
     * @return list<Finding>
     */
    private static function cursors(array $statements, string $relative): array
    {
        $findings = [];
        $finder = new NodeFinder;
        $names = $finder->find($statements, static fn (Node $node): bool => $node instanceof Node\Name);
        $namesPager = false;
        foreach ($names as $name) {
            /** @var Node\Name $name */
            $resolved = $name->getAttribute('resolvedName');
            $full = ($resolved instanceof Node\Name ? $resolved : $name)->toString();
            if ($full === 'Illuminate\\Pagination\\Cursor') {
                $findings[] = new Finding($relative, 'line '.$name->getStartLine(), 'cursor', 'names Illuminate\\Pagination\\Cursor; a list pages by a shared pager of App\\Support\\Api, which alone builds, opens and reads a cursor');
            }
            $namesPager = $namesPager || $full === 'App\\Support\\Api\\CursorPager';
        }
        if ($namesPager) {
            $calls = $finder->find($statements, static fn (Node $node): bool => ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
                && $node->name instanceof Node\Identifier && in_array(strtolower($node->name->toString()), ['seal', 'open'], true)
                && ! ($node->var instanceof Node\Expr\Variable && $node->var->name === 'this'));
            foreach ($calls as $call) {
                $findings[] = new Finding($relative, 'line '.$call->getStartLine(), 'cursor', 'calls the cursor pager\'s seal() or open(); a list pages by a shared pager of App\\Support\\Api, which alone builds, opens and reads a cursor');
            }
        }

        return $findings;
    }

    /**
     * Each object built from a page's cursors whose two are not read from one page, in order: a
     * `nextCursor` not followed by the same page's `previousCursor`, and a `previousCursor` not right after
     * its page's `nextCursor`: the rule `listCursors`.
     *
     * @param  array<Node\Stmt>  $statements  The parsed file.
     * @param  string  $relative  Its path from the repository's root.
     * @return list<Finding>
     */
    private static function listCursors(array $statements, string $relative): array
    {
        $findings = [];
        $printer = new Standard;
        $made = (new NodeFinder)->find($statements, static fn (Node $node): bool => $node instanceof Node\Expr\New_);
        foreach ($made as $new) {
            /** @var Node\Expr\New_ $new */
            $arguments = array_values(array_filter($new->args, static fn (Node $argument): bool => $argument instanceof Node\Arg));
            foreach ($arguments as $index => $argument) {
                $cursor = self::pageCursor($argument->value);
                if ($cursor === null) {
                    continue;
                }
                [$name, $page] = $cursor;
                $pageOf = $printer->prettyPrintExpr($page);
                if ($name === 'nextCursor') {
                    $after = isset($arguments[$index + 1]) ? self::pageCursor($arguments[$index + 1]->value) : null;
                    if ($after === null || $after[0] !== 'previousCursor' || $printer->prettyPrintExpr($after[1]) !== $pageOf) {
                        $findings[] = new Finding($relative, 'line '.$argument->getStartLine(), 'listCursors', "passes {$pageOf}->nextCursor without {$pageOf}->previousCursor after it; a list answer's two cursors are read from one page");
                    }

                    continue;
                }
                $before = $index > 0 ? self::pageCursor($arguments[$index - 1]->value) : null;
                if ($before === null || $before[0] !== 'nextCursor' || $printer->prettyPrintExpr($before[1]) !== $pageOf) {
                    $findings[] = new Finding($relative, 'line '.$argument->getStartLine(), 'listCursors', "passes {$pageOf}->previousCursor without {$pageOf}->nextCursor before it; a list answer's two cursors are read from one page");
                }
            }
        }

        return $findings;
    }

    /**
     * Which of a page's two cursors an expression reads, and from what.
     *
     * @param  Node\Expr  $expression  The expression.
     * @return ?array{0: 'nextCursor'|'previousCursor', 1: Node\Expr} Null where it reads neither.
     */
    private static function pageCursor(Node\Expr $expression): ?array
    {
        if (! ($expression instanceof Node\Expr\PropertyFetch || $expression instanceof Node\Expr\NullsafePropertyFetch) || ! $expression->name instanceof Node\Identifier) {
            return null;
        }
        $name = $expression->name->toString();

        return $name === 'nextCursor' || $name === 'previousCursor' ? [$name, $expression->var] : null;
    }

    /**
     * Each place in a file's functions where money is worked outside `Money`: the rule `moneyArithmetic`.
     * Code outside any function is read as the function `-`.
     *
     * @param  array<Node\Stmt>  $statements  The parsed file, its names resolved.
     * @param  string  $relative  Its path from the repository's root.
     * @return list<Finding>
     */
    private static function moneyArithmetic(array $statements, string $relative): array
    {
        $findings = [];
        $inPart = MoneyArithmeticAllowlist::inPart($relative);
        $finder = new NodeFinder;
        $printer = new Standard;
        $functions = [];
        foreach ($finder->findInstanceOf($statements, Node\Stmt\ClassLike::class) as $class) {
            foreach ($class->getMethods() as $method) {
                $functions[((string) $class->name).'::'.$method->name->toString()] = $method->stmts ?? [];
            }
        }
        foreach ($finder->findInstanceOf($statements, Node\Stmt\Function_::class) as $function) {
            $functions[$function->name->toString()] = $function->stmts;
        }
        $functions['-'] = self::outsideFunctions($statements);
        foreach ($functions as $name => $body) {
            $passed = MoneyArithmeticAllowlist::isNotMoney($relative, $name);
            foreach ($finder->find($body, static fn (Node $node): bool => true) as $node) {
                $problem = self::moneyProblem($node, $inPart && ! $passed);
                if ($problem !== null) {
                    $findings[] = new Finding($relative, $name, 'moneyArithmetic', $problem.': '.$printer->prettyPrintExpr($node instanceof Node\Expr ? $node : new Node\Scalar\String_('')).'; work it with Money\'s operations');
                }
            }
        }

        return $findings;
    }

    /**
     * The parts of a file outside any named function or method: its statements, a class's constants,
     * properties and cases, and the closures among them.
     *
     * @param  array<Node\Stmt>  $statements  The parsed file, or a namespace's or a class's statements.
     * @return list<Node>
     */
    private static function outsideFunctions(array $statements): array
    {
        $outside = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Node\Stmt\Namespace_ || $statement instanceof Node\Stmt\ClassLike) {
                array_push($outside, ...self::outsideFunctions($statement->stmts));
            } elseif (! $statement instanceof Node\Stmt\Function_ && ! $statement instanceof Node\Stmt\ClassMethod) {
                $outside[] = $statement;
            }
        }

        return $outside;
    }

    /**
     * What one node does to money outside `Money`, or null when it does nothing of the sort.
     *
     * @param  Node  $node  The node.
     * @param  bool  $inPart  Whether the node is in a money part, outside the list of divisions that are not of money.
     */
    private static function moneyProblem(Node $node, bool $inPart): ?string
    {
        $divides = $node instanceof Node\Expr\BinaryOp\Div || $node instanceof Node\Expr\BinaryOp\Mod
            || $node instanceof Node\Expr\AssignOp\Div || $node instanceof Node\Expr\AssignOp\Mod;
        $multiplies = $divides || $node instanceof Node\Expr\BinaryOp\Mul || $node instanceof Node\Expr\AssignOp\Mul;
        $rounds = $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name
            && in_array(strtolower($node->name->toString()), ['intdiv', 'round', 'floor', 'ceil', 'fdiv', 'number_format'], true);
        if (($multiplies || $rounds) && self::readsAmount($node)) {
            return 'a product, a division or a rounding of an amount';
        }
        if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name && in_array($node->class->toString(), ['App\Support\Memberships\Money', 'App\Http\Resources\Memberships\Money', 'App\ApiClient\Money'], true)
            && isset($node->args[0]) && $node->args[0] instanceof Node\Arg && self::holdsArithmetic($node->args[0]->value)) {
            return 'an amount made by arithmetic';
        }
        $adds = $node instanceof Node\Expr\BinaryOp\Plus || $node instanceof Node\Expr\BinaryOp\Minus
            || $node instanceof Node\Expr\AssignOp\Plus || $node instanceof Node\Expr\AssignOp\Minus;
        if ($adds && self::besideMoneyAmount($node)) {
            return 'a sum or a difference of a Money\'s amount';
        }
        if ($inPart && ($divides || $rounds)) {
            return 'a division or a rounding in a money part';
        }

        return null;
    }

    /**
     * Whether an operator's operands or a call's arguments read a property named `amount`.
     *
     * @param  Node  $node  The operator or the call.
     */
    private static function readsAmount(Node $node): bool
    {
        $operands = match (true) {
            $node instanceof Node\Expr\BinaryOp => [$node->left, $node->right],
            $node instanceof Node\Expr\AssignOp => [$node->var, $node->expr],
            $node instanceof Node\Expr\FuncCall => array_map(static fn (Node $arg): Node => $arg, $node->args),
            default => [],
        };

        return (new NodeFinder)->findFirst($operands, static fn (Node $found): bool => ($found instanceof Node\Expr\PropertyFetch || $found instanceof Node\Expr\NullsafePropertyFetch)
            && $found->name instanceof Node\Identifier && $found->name->toString() === 'amount') !== null;
    }

    /**
     * Whether an expression holds an arithmetic operator: `+`, `-`, `*`, `/`, `%` or a minus sign.
     *
     * @param  Node\Expr  $expression  The expression.
     */
    private static function holdsArithmetic(Node\Expr $expression): bool
    {
        return (new NodeFinder)->findFirst([$expression], static fn (Node $found): bool => $found instanceof Node\Expr\UnaryMinus
            || $found instanceof Node\Expr\BinaryOp\Plus || $found instanceof Node\Expr\BinaryOp\Minus || $found instanceof Node\Expr\BinaryOp\Mul
            || $found instanceof Node\Expr\BinaryOp\Div || $found instanceof Node\Expr\BinaryOp\Mod) !== null;
    }

    /**
     * Whether either side of a `+` or a `-` is a Money's amount read through its holder, `->amount->amount`.
     *
     * @param  Node\Expr\BinaryOp|Node\Expr\AssignOp  $node  The sum or the difference.
     */
    private static function besideMoneyAmount(Node\Expr\BinaryOp|Node\Expr\AssignOp $node): bool
    {
        $sides = $node instanceof Node\Expr\BinaryOp ? [$node->left, $node->right] : [$node->var, $node->expr];
        foreach ($sides as $side) {
            if (($side instanceof Node\Expr\PropertyFetch || $side instanceof Node\Expr\NullsafePropertyFetch)
                && $side->name instanceof Node\Identifier && $side->name->toString() === 'amount'
                && ($side->var instanceof Node\Expr\PropertyFetch || $side->var instanceof Node\Expr\NullsafePropertyFetch)
                && $side->var->name instanceof Node\Identifier && $side->var->name->toString() === 'amount') {
                return true;
            }
        }

        return false;
    }

    /**
     * Each property of a class or a trait, a promoted parameter of its constructor included, whose type
     * names a database connection: the rule `keptConnection`.
     *
     * @param  array<Node\Stmt>  $statements  The parsed file, its names resolved.
     * @param  string  $relative  Its path from the repository's root.
     * @param  ClassesAsked  $asked  Where each class asked about is noted.
     * @return list<Finding>
     */
    private static function keptConnections(array $statements, string $relative, ClassesAsked $asked): array
    {
        $findings = [];
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($statements, Node\Stmt\ClassLike::class) as $class) {
            $types = [];
            foreach ($class->getProperties() as $property) {
                $types[] = [$property->type, '$'.$property->props[0]->name->toString()];
            }
            foreach ($class->getMethod('__construct')->params ?? [] as $parameter) {
                if ($parameter->flags !== 0 && $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                    $types[] = [$parameter->type, '$'.$parameter->var->name];
                }
            }
            foreach ($types as [$type, $name]) {
                $connection = $type === null ? null : $finder->findFirst([$type], static fn (Node $node): bool => $node instanceof Node\Name && self::isConnection($node->toString(), $asked));
                if ($connection instanceof Node\Name) {
                    $findings[] = new Finding($relative, (string) $class->name, 'keptConnection', $name.' keeps a '.$connection->toString().'; the class keeps a ConnectionResolverInterface and asks it for the connection at each call');
                }
            }
        }

        return $findings;
    }

    /**
     * What each test class of a file does with the clock, by its name: its parent, whether it overrides
     * `travelBack()`, whether it calls it, and whether its `setUp()` leaves the clock stopped after
     * `parent::setUp()` (its last call that moves the clock after that one stops it).
     *
     * @param  array<Node\Stmt>  $statements  The parsed file, its names resolved.
     * @param  string  $relative  Its path from the repository's root.
     * @return array<string, array{file: string, parent: ?string, overrides: bool, callsBack: bool, stopsInSetUp: bool}>
     */
    private static function getClockDetails(array $statements, string $relative): array
    {
        $details = [];
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($statements, Node\Stmt\Class_::class) as $class) {
            if ($class->namespacedName === null) {
                continue;
            }
            $setUp = $class->getMethod('setUp');
            $details[$class->namespacedName->toString()] = [
                'file' => $relative,
                'parent' => $class->extends?->toString(),
                'overrides' => $class->getMethod('travelBack') !== null,
                'callsBack' => $finder->findFirst($class->stmts, static fn (Node $node): bool => $node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toString() === 'travelBack') !== null,
                'stopsInSetUp' => $setUp !== null && self::leavesTheClockStopped($setUp),
            ];
        }

        return $details;
    }

    /**
     * Whether a set-up's last call that moves the clock after `parent::setUp()` stops it: `travelTo()`,
     * `freezeTime()`, `freezeSecond()`, `travel()` or `setTestNow()` with a moment, and not `travelBack()`.
     *
     * @param  Node\Stmt\ClassMethod  $setUp  The set-up.
     */
    private static function leavesTheClockStopped(Node\Stmt\ClassMethod $setUp): bool
    {
        $afterParent = false;
        $stopped = false;
        foreach ((new NodeFinder)->find($setUp->stmts ?? [], static fn (Node $node): bool => ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall) && $node->name instanceof Node\Identifier) as $call) {
            /** @var Node\Expr\MethodCall|Node\Expr\StaticCall $call */
            $name = $call->name instanceof Node\Identifier ? $call->name->toString() : '';
            if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->class->toString() === 'parent' && $name === 'setUp') {
                $afterParent = true;
            } elseif ($afterParent && in_array($name, ['travelTo', 'freezeTime', 'freezeSecond', 'travel'], true)) {
                $stopped = true;
            } elseif ($afterParent && $name === 'setTestNow') {
                $stopped = $call->args !== [];
            } elseif ($afterParent && $name === 'travelBack') {
                $stopped = false;
            }
        }

        return $stopped;
    }

    /**
     * Each test class that calls `travelBack()` where a class of its line, itself or a base case, leaves
     * the clock stopped at the end of its set-up and no class from that one down overrides `travelBack()`:
     * the rule `stoppedClock`. The line is followed through the files read.
     *
     * @param  array<string, array{file: string, parent: ?string, overrides: bool, callsBack: bool, stopsInSetUp: bool}>  $classes  What each test class does with the clock, by its name.
     * @return list<Finding>
     */
    private static function stoppedClocks(array $classes): array
    {
        $findings = [];
        foreach ($classes as $name => $details) {
            if (! $details['callsBack']) {
                continue;
            }
            $overridden = false;
            for ($class = $name; $class !== null && isset($classes[$class]); $class = $classes[$class]['parent']) {
                if ($classes[$class]['overrides']) {
                    $overridden = true;
                }
                if ($classes[$class]['stopsInSetUp'] && ! $overridden) {
                    $findings[] = new Finding($details['file'], substr((string) strrchr('\\'.$name, '\\'), 1), 'stoppedClock', 'it calls travelBack(), and '.substr((string) strrchr('\\'.$class, '\\'), 1).' stops the clock in its setUp() after parent::setUp(); stop it before parent::setUp(), or override travelBack() there to return to its moment');

                    break;
                }
            }
        }

        return $findings;
    }

    /**
     * Whether a type's name is a database connection: Laravel's connection interface, its connection class
     * or a class that extends it.
     *
     * @param  string  $type  The type's resolved name.
     * @param  ClassesAsked  $asked  Where each class asked about is noted.
     */
    private static function isConnection(string $type, ClassesAsked $asked): bool
    {
        $connections = ['Illuminate\Database\ConnectionInterface', 'Illuminate\Database\Connection', 'Illuminate\Database\PostgresConnection'];

        return in_array(ltrim($type, '\\'), $connections, true)
            || ($asked->exists($type) && is_subclass_of($type, 'Illuminate\Database\ConnectionInterface'));
    }
}
