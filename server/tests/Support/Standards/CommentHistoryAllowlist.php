<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * Where a comment is still to be read for a word of what was, for the standards test's rule `commentHistory`
 * ({@see StandardsChecker}): nothing in a comment says what was (docs/codingStandards.md, Comments,
 * documentation and voice), and the list of the folders, and the files that stand in a type folder itself,
 * whose comments nobody has read yet shrinks as each area's comments are read, to nothing.
 *
 * A comment is read, and nothing else: a string literal, a test's name and a sentence a person reads on a
 * screen are not comments. A PHP file's comments are what PHP's own tokenizer calls a comment or a doc
 * comment, a Blade template's are its own, `{{-- --}}`, and HTML's, `<!-- -->`, and a Go file's are `//` to
 * the end of the line and a block comment, outside a string or a rune; each word is found in any case, as a
 * whole word. The migrations, which are never edited once they ran, lock files, the libraries copied in whole,
 * a license, the Arduino sketch, the documents and the reference frontend's client under
 * `referenceFrontend/app/ApiClient/` and `server/app/Enums/Catalogue/Permission.php`, which `./mh api
 * generate` writes from the server's code so that their comments are the controllers' and the catalogue's own,
 * are not read.
 */
final class CommentHistoryAllowlist
{
    /** @var list<string> The words of what was, each found in any case as a whole word. */
    public const array WORDS = [
        'no longer', 'used to', 'where it was', 'was once', 'previously', 'formerly', 'until now', 'not yet',
        'as built', 'is built', 'is not built', 'proposed', '@since',
    ];

    /**
     * @var list<string> The folders, and the files in a type folder itself, whose comments are still to be read, by
     *                   their path from the repository's root. A folder ends in a slash.
     */
    public const array NOT_READ = [
        // The server's tests.
        'server/plugins/AffiniPay/Tests/',
        'server/plugins/FolderBackup/Tests/',
        'server/plugins/GoogleCalendar/Tests/',
        'server/plugins/LocalDisk/Tests/',
        'server/plugins/PayPal/Tests/',
        'server/plugins/QuickBooks/Tests/',
        'server/plugins/SesEmail/Tests/',
        'server/plugins/Slack/Tests/',
        'server/plugins/Square/Tests/',
        'server/plugins/Turnstile/Tests/',
        'server/plugins/Twilio/Tests/',
        'server/plugins/WildApricot/Tests/',
        // The feature tests still to be read.
        'server/tests/Feature/InstructorApplications/',
        'server/tests/Feature/InstructorPay/',
        'server/tests/Feature/IntegrationKeys/',
        'server/tests/Feature/IntegrationScreens/',
        'server/tests/Feature/Integrations/',
        'server/tests/Feature/InvoiceAdjustments/',
        'server/tests/Feature/Items/',
        'server/tests/Feature/JobQueue/',
        'server/tests/Feature/Joining/',
        'server/tests/Feature/Ledger/',
        'server/tests/Feature/LegacySubscriptions/',
        'server/tests/Feature/MailingLists/',
        'server/tests/Feature/MemberPaymentsScreens/',
        'server/tests/Feature/MemberRegisterScreens/',
        'server/tests/Feature/Memberships/',
        'server/tests/Feature/Metrics/',
        'server/tests/Feature/MoneyReports/',
        'server/tests/Feature/NoShows/',
        'server/tests/Feature/Notifications/',
        'server/tests/Feature/PaymentReports/',
        'server/tests/Feature/Payments/',
        'server/tests/Feature/People/',
        'server/tests/Feature/PeopleSets/',
        'server/tests/Feature/Permissions/',
        'server/tests/Feature/PortalGround/',
        'server/tests/Feature/Pricing/',
        'server/tests/Feature/Production/',
        'server/tests/Feature/Programs/',
        'server/tests/Feature/PublicCalendarScreens/',
        'server/tests/Feature/PublicSessionScreens/',
        'server/tests/Feature/Purchases/',
        'server/tests/Feature/RateLimits/',
        'server/tests/Feature/ReadIn/',
        'server/tests/Feature/Recovery/',
        'server/tests/Feature/Referrals/',
        'server/tests/Feature/Registrations/',
        'server/tests/Feature/Reimbursements/',
        'server/tests/Feature/Reports/',
        'server/tests/Feature/Samples/',
        'server/tests/Feature/Scheduling/',
        'server/tests/Feature/Search/',
        'server/tests/Feature/SearchedRecords/',
        'server/tests/Feature/SecondFactor/',
        'server/tests/Feature/SecondFactorPages/',
        'server/tests/Feature/SessionChangeRequests/',
        'server/tests/Feature/SessionListings/',
        'server/tests/Feature/SessionRequests/',
        'server/tests/Feature/SessionReviews/',
        'server/tests/Feature/Sessions/',
        'server/tests/Feature/Settings/',
        'server/tests/Feature/ShadowBilling/',
        'server/tests/Feature/SignIn/',
        'server/tests/Feature/SignInFlows/',
        'server/tests/Feature/SignInPages/',
        'server/tests/Feature/Stage/',
        'server/tests/Feature/Stubs/',
        'server/tests/Feature/System/',
        'server/tests/Feature/SystemScreens/',
        'server/tests/Feature/Tasks/',
        'server/tests/Feature/TeachingOffers/',
        'server/tests/Feature/TimeEntries/',
        'server/tests/Feature/Violations/',
        'server/tests/Feature/WebsiteDirectory/',
        // The reference frontend's tests.
        'referenceFrontend/tests/',
        // The plugins' tests, read with the other tests.
    ];

    /**
     * Whether a file's comments are read for the words at all.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        if (! str_ends_with($relative, '.php') && ! str_ends_with($relative, '.go') && str_contains(basename($relative), '.')) {
            return false;
        }
        foreach (self::NOT_READ as $entry) {
            if ($relative === $entry || (str_ends_with($entry, '/') && str_starts_with($relative, $entry))) {
                return false;
            }
        }

        return ! str_starts_with($relative, 'docs/') && ! str_starts_with($relative, 'referenceFrontend/app/ApiClient/')
            && $relative !== 'server/app/Enums/Catalogue/Permission.php'
            && ! str_contains($relative, '/database/migrations/')
            && ! str_ends_with($relative, '.lock') && ! str_ends_with($relative, '-lock.json')
            && ! str_starts_with(basename($relative), 'LICENSE') && ! str_contains($relative, '/public/assets/vendor/');
    }

    /**
     * The comments of a file, by the number of each line they stand on: a comment that runs over several lines
     * gives one entry a line.
     *
     * @param  string  $text  The file's contents.
     * @param  string  $relative  Its path from the repository's root, which says how its comments are written.
     * @return array<int, string> Each line's comment text, by the line's number from one.
     */
    public static function commentsIn(string $text, string $relative): array
    {
        if (str_ends_with($relative, '.blade.php')) {
            return self::spans($text, '/\{\{--.*?--\}\}|<!--.*?-->/s');
        }
        if (str_ends_with($relative, '.go')) {
            return self::goComments($text);
        }

        return self::phpComments($text);
    }

    /**
     * Whether a comment's line holds a word of what was.
     *
     * @param  string  $comment  The comment's text on one line.
     */
    public static function holdsHistory(string $comment): bool
    {
        $words = implode('|', array_map(static fn (string $word): string => preg_quote($word, '/'), self::WORDS));

        return preg_match('/(?<![\w@])(?:'.$words.')(?![\w-])/i', $comment) === 1;
    }

    /**
     * The comments PHP's tokenizer finds, by line.
     *
     * @param  string  $text  The file's contents.
     * @return array<int, string>
     */
    private static function phpComments(string $text): array
    {
        $comments = [];
        foreach (token_get_all($text) as $token) {
            if (! is_array($token) || ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT)) {
                continue;
            }
            self::addLines($comments, $token[1], $token[2]);
        }

        return $comments;
    }

    /**
     * The comments of a Go file, by line: a `//` comment to the end of its line and a block comment, outside
     * an interpreted string, a raw string and a rune.
     *
     * @param  string  $text  The file's contents.
     * @return array<int, string>
     */
    private static function goComments(string $text): array
    {
        $comments = [];
        $length = strlen($text);
        $line = 1;
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === "\n") {
                $line++;

                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                for ($i++; $i < $length && $text[$i] !== $char; $i++) {
                    if ($text[$i] === "\n") {
                        $line++;
                    } elseif ($text[$i] === '\\' && $char !== '`') {
                        $i++;
                    }
                }

                continue;
            }
            if ($char === '/' && $i + 1 < $length && ($text[$i + 1] === '/' || $text[$i + 1] === '*')) {
                $end = $text[$i + 1] === '/' ? strpos($text, "\n", $i) : strpos($text, '*/', $i + 2);
                $end = $end === false ? $length : ($text[$i + 1] === '/' ? $end : $end + 2);
                $comment = substr($text, $i, $end - $i);
                self::addLines($comments, $comment, $line);
                $line += substr_count($comment, "\n");
                $i = $end - 1;
            }
        }

        return $comments;
    }

    /**
     * The pieces of a text a pattern matches, by line.
     *
     * @param  string  $text  The text.
     * @param  string  $pattern  The pattern, matched across lines.
     * @return array<int, string>
     */
    private static function spans(string $text, string $pattern): array
    {
        $comments = [];
        preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$comment, $offset]) {
            self::addLines($comments, $comment, substr_count($text, "\n", 0, $offset) + 1);
        }

        return $comments;
    }

    /**
     * Add a comment's lines to the map, from the line it begins on.
     *
     * @param  array<int, string>  $comments  The map, by line number.
     * @param  string  $comment  The comment's whole text.
     * @param  int  $line  The number of the line it begins on.
     */
    private static function addLines(array &$comments, string $comment, int $line): void
    {
        foreach (preg_split('/\R/', $comment) ?: [] as $index => $piece) {
            $comments[$line + $index] = ($comments[$line + $index] ?? '').$piece;
        }
    }
}
