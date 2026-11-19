<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\PermissionKey;
use Illuminate\View\Compilers\BladeCompiler;
use Tests\TestCase;

/**
 * A control a person lacks the permission for is drawn disabled, never left out (docs/codingStandards.md,
 * Pages), and the check of it can be run again on every change. Every template is compiled as Blade
 * compiles it, and every class of the frontend but the generated client is read as PHP reads it, so their
 * comments fall away, as the check of the words reads them ({@see WordsTest}).
 *
 * - A view hides no control for want of a permission: no `@if`, `@elseif` or `@unless` reads a name
 *   that begins `$may`, a key that begins `may`, or calls `holds(`. A permission reaches a view only as
 *   the `when` of a kit part.
 * - A key that begins `may` is a permission and nothing else: its value is the question of whether the
 *   person holds a permission, or several joined by `&&` or `||`, with no state of a record joined in.
 * - No page asks a permission the read of who is calling never lists: one that no role and no standing
 *   gives, only a relationship to one record, so that it is held by nobody the page asks of.
 *
 * Two lists name what is still to be swept: each only shrinks, since an entry with nothing left to find
 * fails the check, and the last sweep removes both.
 */
final class DisabledControlsTest extends TestCase
{
    /** @var list<string> Each folder that directly holds a view or a class the first two checks still find. */
    private const array NOT_YET_SWEPT = [
        'app/Http/Controllers/Admin/Certifications',
        'app/Http/Controllers/Admin/Closures',
        'app/Http/Controllers/Admin/Courses',
        'app/Http/Controllers/Admin/Events',
        'app/Http/Controllers/Admin/Memberships',
        'app/Http/Controllers/Admin/Money/Accounts',
        'app/Http/Controllers/Admin/Money/Billing',
        'app/Http/Controllers/Admin/Money/Disputes',
        'app/Http/Controllers/Admin/Money/Invoices',
        'app/Http/Controllers/Admin/Money/Payments',
        'app/Http/Controllers/Admin/Money/Recovery',
        'app/Http/Controllers/Admin/Pages',
        'app/Http/Controllers/Admin/People',
        'app/Http/Controllers/Admin/Reports',
        'app/Http/Controllers/Portal/Home',
        'app/Http/Controllers/Portal/Notifications',
        'app/Http/Controllers/Portal/Registrations',
        'resources/views/admin/agreements',
        'resources/views/admin/billingSwitch',
        'resources/views/admin/certifications',
        'resources/views/admin/classDemand',
        'resources/views/admin/clients',
        'resources/views/admin/closures',
        'resources/views/admin/courses',
        'resources/views/admin/eventCategories',
        'resources/views/admin/events',
        'resources/views/admin/hardware',
        'resources/views/admin/hooks',
        'resources/views/admin/imports',
        'resources/views/admin/keys',
        'resources/views/admin/limits',
        'resources/views/admin/memberships',
        'resources/views/admin/money/accounts',
        'resources/views/admin/money/billing',
        'resources/views/admin/money/discountCodes',
        'resources/views/admin/money/disputes',
        'resources/views/admin/money/invoices',
        'resources/views/admin/money/payments',
        'resources/views/admin/money/recovery',
        'resources/views/admin/money/taxes',
        'resources/views/admin/notifications',
        'resources/views/admin/pages',
        'resources/views/admin/people',
        'resources/views/admin/places',
        'resources/views/admin/plugins',
        'resources/views/admin/plugins/sections',
        'resources/views/admin/queues',
        'resources/views/admin/reports',
        'resources/views/admin/roles',
        'resources/views/admin/searchEngine',
        'resources/views/admin/store',
        'resources/views/components/admin',
        'resources/views/portal',
        'resources/views/portal/registrations',
    ];

    /** @var array<string, string> Each file that names a permission the read of who is calling never lists, with that permission. */
    private const array NEVER_LISTED_STILL_ASKED = [
        'app/Http/Controllers/Admin/Store/ShowRecurringItem.php' => 'members.recurringItem.take',
    ];

    /** @var ?array<string, string> The permissions the read of who is calling never lists, once read ({@see neverListed()}). */
    private static ?array $neverListed = null;

    /** A key that begins `may`, as a string of PHP: `'mayManage'`. */
    private const string MAY_KEY = '/^([\'"])may(?:[A-Z_]|\1)/';

    public function test_no_view_hides_a_control_for_want_of_a_permission(): void
    {
        $found = [];
        foreach ($this->files(['resources/views']) as $path => $php) {
            foreach (self::hidingConditions($php) as $condition) {
                if (! in_array(dirname($path), self::NOT_YET_SWEPT, true)) {
                    $found[] = $path.': '.$condition;
                }
            }
        }

        $this->assertSame([], $found, 'Each of these leaves a control out for want of a permission. Draw it with <x-permitted-action> or another kit part, disabled.');
    }

    public function test_a_key_that_begins_may_holds_whether_a_permission_is_held_and_nothing_else(): void
    {
        $found = [];
        foreach ($this->files(['app']) as $path => $php) {
            foreach (self::keysBesidePermissions($php) as $key) {
                if (! in_array(dirname($path), self::NOT_YET_SWEPT, true)) {
                    $found[] = $path.': '.$key;
                }
            }
        }

        $this->assertSame([], $found, 'Each of these joins state to a permission under a name that begins may. Keep the permission alone under the name, and the state under a name of its own.');
    }

    public function test_no_page_asks_a_permission_the_read_of_who_is_calling_never_lists(): void
    {
        $found = [];
        foreach ($this->files(['app', 'resources/views', 'routes']) as $path => $php) {
            foreach (self::neverListedNamed($php) as $permission) {
                if ((self::NEVER_LISTED_STILL_ASKED[$path] ?? null) !== $permission) {
                    $found[] = $path.': '.$permission;
                }
            }
        }

        $this->assertSame([], $found, 'Each of these asks a permission no role and no standing gives, so it is held by nobody and its control is drawn disabled for everyone.');
    }

    public function test_each_entry_of_the_two_lists_still_has_something_to_find(): void
    {
        $views = $this->files(['resources/views']);
        $classes = $this->files(['app']);
        $unswept = [];
        foreach ($views as $path => $php) {
            if (self::hidingConditions($php) !== []) {
                $unswept[dirname($path)] = true;
            }
        }
        foreach ($classes as $path => $php) {
            if (self::keysBesidePermissions($php) !== []) {
                $unswept[dirname($path)] = true;
            }
        }
        $asked = [];
        foreach ($this->files(['app', 'resources/views', 'routes']) as $path => $php) {
            foreach (self::neverListedNamed($php) as $permission) {
                $asked[$path] = $permission;
            }
        }

        $this->assertSame([], array_values(array_filter(self::NOT_YET_SWEPT, static fn (string $folder): bool => ! isset($unswept[$folder]))), 'These folders are swept: take them off the list.');
        $this->assertSame([], array_diff_assoc(self::NEVER_LISTED_STILL_ASKED, $asked), 'These files no longer ask the permission listed: take them off the list.');
    }

    public function test_the_check_of_views_finds_a_control_hidden_for_a_permission_and_passes_one_hidden_by_state(): void
    {
        $blade = $this->app->make(BladeCompiler::class);
        $hiding = self::hidingConditions($blade->compileString(<<<'BLADE'
            @if ($mayManage) <a href="/new">New course</a> @endif
            @if ($event->canceled) <p>Canceled.</p> @elseif ($instructors['mayAdd']) <a href="/add">Add</a> @endif
            @unless ($access->holds(\App\ApiClient\PermissionKey::SystemJobRetry)) <p>No.</p> @endunless
            BLADE));
        $passing = self::hidingConditions($blade->compileString(<<<'BLADE'
            {{-- @if ($mayManage) --}}
            @if ($course->retired) <p>Retired.</p> @endif
            <x-permitted-action :when="$mayManage" label="New course" testid="newCourse"><a href="/new">New course</a></x-permitted-action>
            BLADE));

        $this->assertCount(3, $hiding);
        $this->assertSame([], $passing, 'State may leave a control out, and a permission reaches a kit part as its when.');
    }

    public function test_the_check_of_keys_finds_state_joined_to_a_permission_and_passes_permissions_alone(): void
    {
        $joined = self::keysBesidePermissions(<<<'PHP'
            <?php
            $view = ['mayEnd' => $this->access->holds(PermissionKey::MembersMembershipEnd) && ! $ended, 'mayRemove' => $mayRemove, 'items' => $items];
            PHP);
        $alone = self::keysBesidePermissions(<<<'PHP'
            <?php
            // 'mayEnd' => $ended,
            $view = [
                'mayEnd' => $this->access->holds(PermissionKey::MembersMembershipEnd),
                'mayChange' => ($access->holds(PermissionKey::MembersPersonUpdate) || $access->holds(PermissionKey::MembersPersonCorrect)) && $holds(PermissionKey::MembersPersonList),
                'items' => $ended,
            ];
            PHP);

        $this->assertSame(["'mayEnd'", "'mayRemove'"], array_map(static fn (string $found): string => explode(' => ', $found)[0], $joined));
        $this->assertSame([], $alone);
    }

    public function test_the_check_of_permissions_finds_one_never_listed_and_passes_one_a_role_gives(): void
    {
        $this->assertSame(['members.recurringItem.take'], self::neverListedNamed('<?php $mayEnd = $access->holds(PermissionKey::MembersRecurringItemTake);'));
        $this->assertSame([], self::neverListedNamed("<?php /** PermissionKey::MembersRecurringItemTake */\n\$mayEnd = \$access->holds(PermissionKey::MembersRecurringItemEnd);"));
    }

    /**
     * The conditions of `if` and `elseif` in compiled PHP that ask a permission: a name that begins
     * `$may`, a key that begins `may`, or a call of `holds(`.
     *
     * @param  string  $php  A compiled template.
     * @return list<string> Each such condition, as written.
     */
    private static function hidingConditions(string $php): array
    {
        $tokens = self::code($php);
        $found = [];
        foreach ($tokens as $at => $token) {
            if (! $token->is([T_IF, T_ELSEIF])) {
                continue;
            }
            $condition = self::bracketed($tokens, $at + 1);
            foreach ($condition as $index => $part) {
                $asks = ($part->is(T_VARIABLE) && str_starts_with($part->text, '$may'))
                    || ($part->is(T_CONSTANT_ENCAPSED_STRING) && preg_match(self::MAY_KEY, $part->text) === 1)
                    || (($part->is(T_STRING) && $part->text === 'holds') || ($part->is(T_VARIABLE) && $part->text === '$holds')) && ($condition[$index + 1]->text ?? '') === '(';
                if ($asks) {
                    $found[] = self::written($condition);
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The keys that begin `may` in PHP whose value is more than whether permissions are held: each with
     * its value, as written.
     *
     * @param  string  $php  A class.
     * @return list<string> Each as `'mayKey' => value`.
     */
    private static function keysBesidePermissions(string $php): array
    {
        $tokens = self::code($php);
        $found = [];
        foreach ($tokens as $at => $token) {
            if (! $token->is(T_CONSTANT_ENCAPSED_STRING) || preg_match(self::MAY_KEY, $token->text) !== 1 || ! ($tokens[$at + 1] ?? null)?->is(T_DOUBLE_ARROW)) {
                continue;
            }
            $value = self::value($tokens, $at + 2);
            if (! self::onlyPermissions(self::written($value))) {
                $found[] = $token->text.' => '.self::written($value);
            }
        }

        return $found;
    }

    /**
     * The permissions a piece of PHP names that the read of who is calling never lists.
     *
     * @param  string  $php  A compiled template or a class.
     * @return list<string> Each permission's key, once for each place it is named.
     */
    private static function neverListedNamed(string $php): array
    {
        $names = self::neverListed();
        $tokens = self::code($php);
        $found = [];
        foreach ($tokens as $at => $token) {
            if ($token->is(T_STRING) && isset($names[$token->text]) && ($tokens[$at - 1] ?? null)?->is(T_DOUBLE_COLON) && str_ends_with((string) ($tokens[$at - 2] ?? null)?->text, 'PermissionKey')) {
                $found[] = $names[$token->text];
            }
        }

        return $found;
    }

    /**
     * Whether a value written without spaces is whether permissions are held and nothing else: calls of
     * `holds(…)`, of a person's or of the question a page is given, joined by `&&` or `||`, grouped or not.
     *
     * @param  string  $value  The value, written without spaces.
     */
    private static function onlyPermissions(string $value): bool
    {
        $call = '(?:\$\w+(?:\??->\w+)*->holds|\$holds)\((?:[^()&|]|\([^()&|]*\))*\)';
        $previous = null;
        while ($previous !== $value) {
            $previous = $value;
            $value = (string) preg_replace('/\((CALL(?:(?:&&|\|\|)CALL)*)\)/', 'CALL', (string) preg_replace('/'.$call.'/', 'CALL', $value));
        }

        return preg_match('/^CALL(?:(?:&&|\|\|)CALL)*$/', $value) === 1;
    }

    /**
     * The permissions of the contract's catalogue that the read of who is calling never lists, by their
     * case's name: of no level, and not held in good standing, so that no role and no standing gives them.
     *
     * @return array<string, string> Each case's name, with its permission's key.
     */
    private static function neverListed(): array
    {
        if (self::$neverListed !== null) {
            return self::$neverListed;
        }
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($contract);
        $names = [];
        foreach ($contract['x-catalogues']['permissions'] as $key => $permission) {
            if ($permission['level'] === 'none' && ($permission['heldInGoodStanding'] ?? false) !== true) {
                $names[PermissionKey::from((string) $key)->name] = (string) $key;
            }
        }
        self::assertArrayHasKey('MembersRecurringItemTake', $names, 'The catalogue is read.');

        return self::$neverListed = $names;
    }

    /**
     * The tokens of PHP that are code: no comment, no whitespace, no text outside PHP.
     *
     * @param  string  $php  The PHP.
     * @return list<\PhpToken>
     */
    private static function code(string $php): array
    {
        return array_values(array_filter(
            \PhpToken::tokenize($php),
            static fn (\PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_CLOSE_TAG, T_OPEN_TAG_WITH_ECHO]),
        ));
    }

    /**
     * The tokens inside the brackets that open at a token, without the brackets.
     *
     * @param  list<\PhpToken>  $tokens  The tokens.
     * @param  int  $at  Where the opening bracket is.
     * @return list<\PhpToken>
     */
    private static function bracketed(array $tokens, int $at): array
    {
        if (($tokens[$at]->text ?? '') !== '(') {
            return [];
        }
        $depth = 0;
        $inside = [];
        for ($index = $at; $index < count($tokens); $index++) {
            $text = $tokens[$index]->text;
            $depth += match ($text) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            if ($depth === 0) {
                break;
            }
            if ($index > $at) {
                $inside[] = $tokens[$index];
            }
        }

        return $inside;
    }

    /**
     * The tokens of a value of an array that starts at a token, up to the comma or the bracket that ends it.
     *
     * @param  list<\PhpToken>  $tokens  The tokens.
     * @param  int  $at  Where the value starts.
     * @return list<\PhpToken>
     */
    private static function value(array $tokens, int $at): array
    {
        $depth = 0;
        $value = [];
        for ($index = $at; $index < count($tokens); $index++) {
            $text = $tokens[$index]->text;
            if ($depth === 0 && in_array($text, [',', ')', ']', ';'], true)) {
                break;
            }
            $depth += match ($text) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            $value[] = $tokens[$index];
        }

        return $value;
    }

    /**
     * Tokens written out without the spaces between them.
     *
     * @param  list<\PhpToken>  $tokens  The tokens.
     */
    private static function written(array $tokens): string
    {
        return implode('', array_map(static fn (\PhpToken $token): string => $token->text, $tokens));
    }

    /**
     * Every template, compiled, and every PHP file of the folders given but the generated client, by its
     * path from the frontend's folder.
     *
     * @param  list<string>  $folders  The folders, from the frontend's folder.
     * @return array<string, string>
     */
    private function files(array $folders): array
    {
        $blade = $this->app->make(BladeCompiler::class);
        $files = [];
        foreach ($folders as $folder) {
            $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($folder), \FilesystemIterator::SKIP_DOTS));
            foreach ($walk as $file) {
                if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }
                $path = substr($file->getPathname(), strlen(base_path()) + 1);
                if (str_starts_with($path, 'app/ApiClient/')) {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $files[$path] = str_ends_with($path, '.blade.php') ? $blade->compileString($source) : $source;
            }
        }
        ksort($files);

        return $files;
    }
}
