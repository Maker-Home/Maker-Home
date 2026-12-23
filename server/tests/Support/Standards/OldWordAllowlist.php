<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * Where an old word may still stand, for the standards test's rule `oldWord` ({@see StandardsChecker}).
 * Each old word has its own allowlist.
 *
 * - `provider`: the installable folder that connects an outside system is a plugin, and the word
 *   "provider" alone is used only in code, for a payment company (`docs/reference/glossary.md`). What keeps it
 *   is a payment provider's names of code, and the framework's and the libraries' own: Laravel's service
 *   providers and user provider, the sign-on library's column, and classes the framework and the libraries
 *   name so.
 * - `queue`: what needs a person is a task on a task list, and the word "queue" alone is no word of this
 *   project (`docs/reference/glossary.md`). What keeps it is the job queue's and the webhook queue's own, in
 *   full, and the framework's: Laravel's queue, its connections, its workers and its named queues, which
 *   the job queue's parts and the tests that give a queue of their own name. A comment line is not read
 *   for it. In the task lists' own folders only those names allow it, and every line is read.
 *
 * Each pattern is tried on the text of a line, never on its path, and what it matches is taken out of the
 * line before the word is looked for, so a line that holds an allowed use and a bare one beside it is
 * still found. The migrations that renamed the old names, the tests that name them, this file and the test
 * of the rule name the old words on purpose and are not read; nor are the migrations, which are never
 * edited once they ran, lock files, and the documents, which are held to the words by their own reading.
 */
final class OldWordAllowlist
{
    /** @var array<string, string> Each old word, found in any case, with what a line that holds it is told. */
    public const array WORDS = [
        'provider' => 'the old word for a plugin: a plugin, the outside system, or a payment provider\'s name of code',
        'queue' => 'the word queue alone, which is no word of this project: a task list, a task, or the job queue or the webhook queue in full',
    ];

    /** @var list<string> The old words a comment line is not read for. */
    public const array COMMENTS_NOT_READ = ['queue'];

    /**
     * @var array<string, list<string>> For each old word, the folders, by a part of their path, where only
     *                                  the job queue's and the framework's own names allow it, every line is
     *                                  read, comments too, and nothing of {@see WIDE} or {@see IN_FOLDER}
     *                                  allows it: the task lists' own.
     */
    public const array NOWHERE_ALLOWED = ['queue' => ['/Tasks/', '/TaskLists/', '/taskLists/']];

    /** @var array<string, list<string>> For each old word, what may hold its letters anywhere: the framework's and the libraries' names. */
    public const array ANYWHERE = [
        'provider' => [
            // A payment provider's names of code (`docs/reference/glossary.md`, payment company).
            '/[A-Za-z]*[Pp]rovider(?:IdFields|Reference|RecordId|Status|CustomerReference)[A-Za-z]*/',
            '/[A-Za-z]*[Aa]tProvider[A-Za-z]*/',
            '/[A-Za-z_]*(?:[Pp]rovider|PROVIDER)_?(?:[Rr]eference|REFERENCE|[Ss]tatus|[Tt]ransactions?|TRANSACTIONS?|[Ff]ault|FAULT|Id\b)[A-Za-z_]*/',
            '/[A-Za-z]*[Pp]rovider(?:Payments|Charges)[A-Za-z]*/',
            // The same name of a payment provider's reference in a path of the frontend, in a path's words.
            '#/provider-reference\b#',
            '/\b(?:createProvider|listProviders|fromProvider)\b/',
            '/\bPROVIDER_(?:TERMS|MONTHS|APART)\b/',
            // A payment provider held by a test or an import: a fake payment gateway, a company's own terms.
            '/\$(?:this->)?providers?\b/',
            '/->provider\b(?!\()/',
            '/\bPROVIDER_REFERENCE(?:_FORM)?\b/',
            '/[A-Za-z]*ServiceProvider[A-Za-z]*/',
            '/[Ss]ervice[ _]?[Pp]roviders?/',
            '/App\\\\+Providers/',
            '#app/Providers#',
            "/app_path\\('Providers/",
            '#bootstrap/providers\.php#',
            '/\b(?:defaultProviders|getLoadedProviders|getProviderName)\b/',
            '/[Uu]ser providers?/',
            '/\b(?:UserProvider|SignInSessionProvider|DataProvider|LockProvider|TwoFactorAuthenticationProvider)\b/',
            '/[A-Za-z]*FailedJobProvider[A-Za-z]*/',
            "/->provider\\('signInSessions'/",
        ],
        'queue' => [
            // The job queue and the webhook queue, in full, and the job queue's own names.
            '/[A-Za-z_]*(?:JobQueue|jobQueue|job_queue|LongQueue|WebhookQueue)[A-Za-z_]*/',
            '/\b[Jj]ob queues?\b/',
            '/\b[Ww]ebhook queues?\b/',
            // Laravel's queue: its namespace, its contracts and traits, its commands, its configuration and its verbs.
            '/Illuminate\\\\+[\w\\\\]*Queue\w*/',
            '/\b(?:ShouldQueue|Queueable|QueueingFactory|QueueFactory|QueueManager|DatabaseQueue|InteractsWithQueue|withFakeQueueInteractions)\b/',
            '/\bqueue:[a-z-]+/',
            '/--queue\b[=\w\-]*/',
            "/config\\('queue\\./",
            "/'queue\\.failer'/",
            '#config/queue\.php#',
            '/\bonQueue\b/',
            '/->queue\(/',
            '/[A-Za-z_]*[Ee]nqueue\w*/',
            '/[A-Za-z_]*[Qq]ueued[A-Za-z_]*/',
            // The named queues the job queue's parts push onto, and the job that queues unlock moments.
            '/\b(?:Files|Hook|Payments|Search|SignInPages)Queue\b/',
            '/\bQueuePayload\w*/',
            '/\bQueueUnlockMoments\b/',
            // The job queue's list of the queues its workers take from, and a hook test's queue of deliveries.
            '/\b(?:servedQueues|deliveryQueue)\b/',
            // A queue column of Laravel's own tables, jobs and failed_jobs.
            "/\\b(?:where|whereIn|value|pluck|orderBy)\\('queue'/",
            "/\\b(?:insert|insertGetId)\\(\\['queue'/",
            // The admin's page of the job queue.
            '#\badmin[./]jobs[./]queue\b#',
            '#\bjobs/queue\b#',
        ],
    ];

    /**
     * @var array<string, list<string>> For each old word, what may hold its letters anywhere but in the
     *                                  folders of {@see NOWHERE_ALLOWED}: a variable, a key and the verb.
     */
    public const array WIDE = [
        'queue' => [
            '/\bqueue(?:Cookie|Window|Places|State|Stuck)\b/',
            '/\b(?:hook|delivery|waiting|running|default|own|work|every)Queues?\b/',
            '/\b(?:servedQueues|isQueueWorker|handOnByQueue|byQueue|queuesGiven)\b/',
            // Laravel's own name for the queue a job goes on: a job's and a connection's `queue`, and a variable
            // or a key that holds one, as in a test that gives the job queue a queue of its own.
            '/\$(?:this->)?queues?\b/',
            '/->queue\b/',
            "/'queue'\s*=>/",
            "/\['queue'\]/",
            '/\bQueue::(?:fake|assert\w+|createPayloadUsing)\b/',
            '/\bQueueServiceProvider\b/',
            "/->bound\\('queue'\\)/",
            "/\\['queue',/",
            "/\\.queue'\\)/",
            '/\b[Rr]equeue\w*/',
            // The verb: to put on a queue, as a test's source of bytes and the moments of a window are.
            '/\bfunction queue\(/',
        ],
    ];

    /** @var array<string, array<string, list<string>>> For each old word, what may hold its letters in one file only, by its path from the repository's root. */
    public const array IN_FILE = [
        'provider' => [
            'server/config/app.php' => ["/'providers' =>/"],
            'referenceFrontend/config/app.php' => ["/'providers' =>/"],
            // Laravel's sign-in guards and their user provider are configured here, in the framework's own keys.
            'server/config/auth.php' => ['/[Pp]roviders?/'],
            // The name of the user provider both guards read.
            'server/app/Models/SignIn/SignInSession.php' => ['/\bPROVIDER\b/'],
            // The sign-on library's own column of its clients' table.
            'server/app/Models/SignIn/Client.php' => ['/\bprovider\b/'],
            'server/app/Services/SignIn/ClientService.php' => ['/\bprovider\b/'],
        ],
        'queue' => [
            // The job queue's item, a class of the job queue's own part.
            'server/app/Http/Controllers/Api/System/RetryJobQueueItem.php' => ['/\bQueueItem\b/'],
            'server/app/Http/Resources/Jobs/JobQueueItem.php' => ['/\bQueueItem\b/'],
            'server/tests/Feature/Reports/SystemReportsTest.php' => ['/\bQueueItem\b/'],
            'server/tests/Feature/Scheduling/JobsPermissions.php' => ['/\bQueueItem\b/'],
            // An audit entry written before the task lists had their name keeps the type of record it was written with.
            'referenceFrontend/resources/views/admin/audit/index.blade.php' => ["/'queue(?:Role|SharedPlace|ItemNote|ItemTake|ItemAssignment|ItemResolution)' =>/"],
            // The earlier names of the tables of assignments and notes, which each model asks for until its table has its own.
            'server/app/Models/Tasks/TaskAssignment.php' => ["/'queue_item_assignments', 'queue_item_takes'/"],
            'server/app/Models/Tasks/TaskNote.php' => ["/'queue_item_notes'/"],
            // A vendor's own words: the text company's description of an error code.
            'server/plugins/Twilio/Tests/TwilioReceiverTest.php' => ["/'a queue overflow'/"],
            // The bits a test of the reader feeds its line, one after another.
            'referenceReader/plugins/inputs/wiegand/wiegand_test.go' => ['/\\bqueue\\b/'],
            // The routes of the admin's page of the job queue, under admin/jobs.
            'referenceFrontend/routes/web/adminJobs.php' => ["#'/queue\b#", "/'\.queue'/"],
        ],
    ];

    /** @var array<string, list<string>> For each old word, the folders whose files may hold its letters throughout, by their path from the repository's root. */
    public const array IN_FOLDER = [
        // Laravel's configuration of the job queue, and the job queue's own part, which name its queues and its items throughout.
        'queue' => [
            'server/config/queue.php',
            'server/app/Services/JobQueue/',
            'server/app/Support/JobQueue/',
            'server/app/Jobs/JobQueue/',
            'server/tests/Feature/JobQueue/',
            'server/tests/Unit/JobQueue/',
            'server/tests/Support/JobQueue/',
        ],
    ];

    /** @var list<string> The files that name an old word on purpose, by their path from the repository's root. */
    public const array RECORD = [
        'server/database/migrations/2026_11_14_400000_rename_providers_to_plugins.php',
        'server/tests/Feature/Integrations/RenameToPluginsMigrationTest.php',
        'server/tests/Support/Standards/OldWordAllowlist.php',
        'server/tests/Unit/OldWordRuleTest.php',
        // The tests of migrations that forgot the kept answers of operations by the names they were stored under.
        'server/tests/Feature/BillingSwitch/SourceRollKeptAnswersMigrationTest.php',
        'server/tests/Feature/People/HasPhotoKeptAnswersMigrationTest.php',
    ];

    /** The beginnings of a line that is a comment. */
    private const array COMMENT = ['//', '#', '/*', '*', '{{--', '<!--', ';'];

    /**
     * Whether a file is read for the old words at all: not a migration, a lock file, a document or one of
     * {@see RECORD}.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        return ! in_array($relative, self::RECORD, true)
            && ! str_contains($relative, '/database/migrations/')
            && ! str_ends_with($relative, '.lock') && ! str_ends_with($relative, '-lock.json')
            && ! str_ends_with($relative, '.md');
    }

    /**
     * The first old word a line of a file holds where nothing above allows it, or null where it holds none.
     *
     * @param  string  $line  The line's text.
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function oldWordIn(string $line, string $relative): ?string
    {
        foreach (array_keys(self::WORDS) as $word) {
            if (self::holds($word, $line, $relative)) {
                return $word;
            }
        }

        return null;
    }

    /**
     * Whether a line of a file holds one old word where nothing above allows it.
     *
     * @param  string  $word  The old word.
     * @param  string  $line  The line's text.
     * @param  string  $relative  The file's path from the repository's root.
     */
    private static function holds(string $word, string $line, string $relative): bool
    {
        if (stripos($line, $word) === false) {
            return false;
        }
        foreach (self::NOWHERE_ALLOWED[$word] ?? [] as $part) {
            if (str_contains($relative, $part)) {
                $left = (string) preg_replace([...self::ANYWHERE[$word], ...(self::IN_FILE[$word][$relative] ?? [])], '', $line);

                return stripos($left, $word) !== false;
            }
        }
        if (in_array($word, self::COMMENTS_NOT_READ, true)) {
            $trimmed = ltrim($line);
            foreach (self::COMMENT as $start) {
                if (str_starts_with($trimmed, $start)) {
                    return false;
                }
            }
        }
        foreach (self::IN_FOLDER[$word] ?? [] as $folder) {
            if (str_starts_with($relative, $folder)) {
                return false;
            }
        }
        $left = (string) preg_replace([...self::ANYWHERE[$word], ...(self::WIDE[$word] ?? []), ...(self::IN_FILE[$word][$relative] ?? [])], '', $line);

        return stripos($left, $word) !== false;
    }
}
