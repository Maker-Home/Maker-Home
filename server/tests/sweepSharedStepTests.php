<?php

/*
 * Finds the integration tests that prove again, on one endpoint, a step the pipeline does once and a rule
 * test or a census already holds (docs/codingStandards.md, What every change needs, and the reviewer's
 * checklist), outside the critical areas, and lists each with its file and the test that already holds it.
 * With --delete it deletes them, and then every private method, constant and method of data sets of the class that
 * nothing names any more; a file left with no test is deleted. It is re-runnable: a second run finds nothing.
 *
 * A test is found by its name and its body. Its name, less every phrase of a shared step, leaves only the
 * words that join them ("and", "is refused", "nothing is made"); and its body does what the name says. A test
 * that names something of the endpoint's own beside the shared step is left.
 *
 * php tests/sweepSharedStepTests.php            List what would be deleted
 * php tests/sweepSharedStepTests.php --delete   Delete it
 */

declare(strict_types=1);

use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

require __DIR__.'/../vendor/autoload.php';

$delete = in_array('--delete', is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], true);
$root = __DIR__.'/Feature';

// The critical areas' folders, the folders another package is editing, and the words of file names it is editing.
$skippedFolders = '/^(SignIn\w*|SecondFactor\w*|Frontend\w*|Billing\w*|Payments|PaymentReports|Purchases|Checkouts|CheckoutGuard|Ledger|Recovery|Access|AccessCards|Badges|Permissions|IntegrationKeys|People|Registrations|WebsiteDirectory|Samples|Api|Includes|Contract|Seams)$/';
$skippedFiles = '/(Photo|Reference|Presence|CurrentToken|CalendarInstructor|Registrant)/';

// Each row of the table: what is proven again, and the test that already holds it.
$rows = [
    1 => ['A key or a caller without the permission is refused', 'Permissions/OperationPermissionTest'],
    2 => ['A personal token or the frontend\'s key records the person; the tag is held', 'IntegrationKeys\ActedByCaller, its copies kept in the critical areas (Permissions/KeyRolesTest, AccessCards/KeyAssignAccessCardTest); the tag: Api/IfMatchTest'],
    3 => ['While the key\'s column is pending a key is refused, 503', 'Audit/KeyColumnsCensusTest'],
    4 => ['A repeat with the same idempotency key answers the first', 'Api/PipelineTest (the idempotency step), driven by Permissions/AddressedWalkTest and Api/EveryListTest'],
    5 => ['An undeclared input field is refused', 'Api/PipelineTest (the input step), Permissions/PermissionRuleTest'],
    6 => ['The operation refuses what its declarations refuse', 'Permissions/RefusalRuleTest, Permissions/OperationPermissionTest'],
    7 => ['A merge moves the rows to the person kept', 'Audit/PersonMergeCensusTest'],
];

// The phrases of each shared step, as they stand in a test's name.
$phrases = [
    1 => [
        '(a|every|the)_(key|caller|person|member)_without_(the|its|their)_permission',
        'a_key_alone',
        '(is|are)_refused_without_(the|its|their)_permission',
        'without_(the|its|their)_permission',
        'a_key_that_holds_it_is_answered',
        'is_refused_by_the_permission_function',
        'is_refused_for_a_row_as_for_an_id_of_none',
    ],
    2 => [
        '(a_person_|a_persons_act_)?a_personal_token_and_the_frontends_key_beside_a_persons_token_each_(record|name|act_as)_the_person',
        'a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is',
        'an_integration_key_is_held_to_the_tag_as_a_person_is',
        'a_personal_token_records_its_person',
        'a_persons_[a-z]+(_and_[a-z]+)?_names?_the_person(_and_so_do_a_personal_token_and_the_frontends_key_beside_a_token)?',
        'a_persons_[a-z]+_and_a_personal_tokens_name_the_person',
        'a_persons_acts_name_the_person',
    ],
    4 => [
        'a_repeat(ed)?(_of_[a-z_]+?)?_with_(the_same|one|its)_(idempotency_)?key',
        'a_repeated_key',
        'the_same_key_sent_again',
        'a_[a-z]+_sent_twice_(with|under)_one_(idempotency_)?key',
        'a_second_[a-z]+_with_the_same_key',
        '(makes|adds|opens|keeps|assigns|records|signs|sends|writes)_(one|once|no_second)(_[a-z]+)?',
        'answers?_the_first(_[a-z]+)?',
        'is_answered_(as|with)_the_first(_[a-z]+)?',
        'is_made_once_under_one_idempotency_key_and_not_at_all_without_one',
    ],
    5 => [
        'an_undeclared_(input_)?field',
        'refuses_an_undeclared_(input_)?field',
    ],
    6 => [
        '(the_operations?|listing(_[a-z]+)?|reading_and_changing_a_[a-z]+|each_operation|the_[a-z]+_operations)_refuses?_what_(its|their)_declarations_refuse',
    ],
];

// The words that only join the phrases.
$joining = ['and', 'is', 'are', 'refused', 'the', 'it', 'nothing', 'made', 'changes', 'changed', 'added', 'recorded', 'marked', 'blocked', 'scheduled', 'starts', 'start', 'written', 'removed', 'done', 'once', 'one', 'first', 'answer', 'answers', 'answered', 'call', 'was', 'as', 'with', 'gives', 'writes', 'more', 'nothing', 'none', 'again', 'before'];

// What each row's body must do as well.
$bodies = [
    1 => '/assertStatus\(40[13]\)|permissionMissing|assertForbidden/',
    2 => '/PersonalToken|frontend|If-Match|withTagOf|etag|by_person_id|ByPersonId|actor/i',
    4 => '/Idempotency|\$key\b|, \'[a-z]+-\'\./i',
    5 => '/undeclared|assertStatus\(4(00|22)\)|unknownField|fields/i',
    6 => '/assertStatus\(4\d\d\)/',
];

// A merge test goes only where the merge census proves every table it reads: not one the census lists as held by
// no row of its world, named in the body by the table or by its model.
$census = (string) file_get_contents($root.'/Audit/PersonMergeCensusTest.php');
preg_match('/NOT_IN_THE_WORLD = \[(.*?)\];/s', $census, $list);
preg_match_all("/'([a-z_]+)\\.([a-z_]+)'/", $list[1] ?? '', $unproven);
$unprovenTables = array_values(array_unique($unproven[1]));
// A column of its own name is named too; `person_id`, which every part has, is not.
$unprovenColumns = array_values(array_unique(array_filter($unproven[2], static fn (string $column): bool => $column !== 'person_id')));
$models = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../app/Models', FilesystemIterator::SKIP_DOTS)) as $model) {
    $text = (string) file_get_contents((string) $model);
    if (preg_match("/#\\[Table\\('([a-z_]+)'\\)\\]/", $text, $table) === 1 && preg_match('/^final class (\w+)/m', $text, $class) === 1) {
        $models[$table[1]][] = $class[1];
    }
}
$unprovenNames = $unprovenColumns;
foreach ($unprovenTables as $table) {
    $unprovenNames = [...$unprovenNames, "'".$table."'", ...array_map(static fn (string $class): string => $class, $models[$table] ?? [])];
}

$parser = (new ParserFactory)->createForNewestSupportedVersion();
$finder = new NodeFinder;
$found = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$paths = [];
foreach ($files as $file) {
    $path = (string) $file;
    if (str_ends_with($path, 'Test.php')) {
        $paths[] = $path;
    }
}
sort($paths);

foreach ($paths as $path) {
    $relative = substr($path, strlen($root) + 1);
    $folder = explode('/', $relative)[0];
    if (! str_contains($relative, '/') || preg_match($skippedFolders, $folder) === 1 || preg_match($skippedFiles, basename($relative)) === 1) {
        continue;
    }
    $code = (string) file_get_contents($path);
    // A rule test and a census hold what is swept, so neither is ever swept.
    if (str_contains($code, "#[Group('rules')]") || in_array($relative, ['Audit/PersonMergeCensusTest.php', 'Audit/KeyColumnsCensusTest.php'], true)) {
        continue;
    }
    $statements = $parser->parse($code) ?? [];
    $class = $finder->findFirstInstanceOf($statements, Class_::class);
    if (! $class instanceof Class_) {
        continue;
    }
    $methods = array_filter($class->getMethods(), static fn (ClassMethod $method): bool => str_starts_with($method->name->toString(), 'test_'));
    $dependedOn = [];
    preg_match_all("/#\[Depends\('([a-z0-9_]+)'\)\]/", $code, $depends);
    foreach ($depends[1] as $name) {
        $dependedOn[$name] = true;
    }
    foreach ($methods as $method) {
        $name = $method->name->toString();
        if (isset($dependedOn[$name])) {
            continue;
        }
        $lines = explode("\n", $code);
        $body = implode("\n", array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $words = substr($name, strlen('test_'));
        $matched = [];

        // The key's column pending: the body drops a key's column alone and is answered 503 for the key.
        if (preg_match('/^while_(the|a)_(keys_)?columns?_(is|are)_pending_a_key_is_refused(_and_a_[a-z_]+|_an_[a-z]+)?$/', $words) === 1
            && preg_match_all("/DROP COLUMN ([a-z_]+)|whileColumn(?:Is)?Pending\\(\\$?'?[a-z_]+'?, '([a-z_]+)'/", $body, $dropped) > 0
            && array_filter(array_map(static fn (string $one, string $other): string => $one.$other, $dropped[1], $dropped[2]), static fn (string $column): bool => ! str_ends_with($column, '_by_integration_key_id')) === []
            && preg_match('/assertStatus\(503\)|unavailable|assertUnavailable/i', $body) === 1) {
            $matched[] = 3;
        }
        // The merge: a test named for moving rows alone, whose body merges.
        if (preg_match('/^a_merge_(moves|carries|gives)_/', $words) === 1
            && preg_match('/keep|drop|withdraw|_ends?_|never|remov|delet|census|nothing_else|later|longer|once|only|refus/', $words) !== 1
            && preg_match('/PersonMerger|PersonMerge\b|->merge\(|\/merge|moveReferences/', $body) === 1
            && array_filter($unprovenNames, static fn (string $name): bool => preg_match('/(?<![\w\\\\])'.preg_quote($name, '/').'(?!\w)/', $body) === 1) === []) {
            $matched[] = 7;
        }
        // The repeat: a test named for a call sent again under one key, with nothing of its own beside it.
        if (preg_match('/^(a_repeat(ed)?|a_replay_repeated|the_same_key|a_second_[a-z]+|a_[a-z]+_(sent_twice|replayed_twice|published_again|sent_again))_([a-z_]+_)?(with|under)_(the_same|one)_(idempotency_)?key(_[a-z]+)*$/', $words) === 1
            && preg_match('/_and_(?!(answers?|is_answered|makes|adds|records|signs|sends|writes|opens|keeps|assigns|told)_)|without|refus|differs|at_once|clash/', $words) !== 1
            && preg_match($bodies[4], $body) === 1) {
            $matched[] = 4;
        }
        if ($matched === []) {
            $rest = $words;
            foreach ($phrases as $row => $patterns) {
                foreach ($patterns as $pattern) {
                    $count = 0;
                    $rest = (string) preg_replace('/(^|_)'.$pattern.'(?=_|$)/', '$1', $rest, -1, $count);
                    if ($count > 0 && preg_match($bodies[$row], $body) === 1) {
                        $matched[] = $row;
                    }
                    if ($count > 0 && preg_match($bodies[$row], $body) !== 1) {
                        $matched[] = 0;
                    }
                }
            }
            $left = array_values(array_filter(explode('_', $rest), static fn (string $word): bool => $word !== '' && ! in_array($word, $joining, true)));
            // Phrases that only join others (answers the first, makes one) prove nothing alone.
            $strong = array_intersect($matched, [1, 2, 5, 6]) !== [] || preg_match('/repeat|same_key|sent_twice|idempotency_key/', $words) === 1;
            if ($left !== [] || in_array(0, $matched, true) || ! $strong) {
                $matched = [];
            }
        }
        $matched = array_values(array_unique($matched));
        sort($matched);
        if ($matched !== []) {
            $found[] = ['path' => $path, 'relative' => $relative, 'folder' => $folder, 'name' => $name, 'rows' => $matched];
        }
    }
}

$byRow = [];
$byFolder = [];
foreach ($found as $test) {
    $row = $test['rows'][0];
    $byRow[$row] = ($byRow[$row] ?? 0) + 1;
    $byFolder[$test['folder']] = ($byFolder[$test['folder']] ?? 0) + 1;
    echo 'row '.implode('+', $test['rows'])."\t".$test['relative']."\t".$test['name']."\t".implode('; ', array_map(static fn (int $one): string => $rows[$one][1], $test['rows']))."\n";
}
echo "\nBy row (a test of several rows counted under its first):\n";
ksort($byRow);
foreach ($byRow as $row => $count) {
    echo "  {$row}. {$rows[$row][0]}: {$count}\n";
}
echo "\nBy folder:\n";
ksort($byFolder);
foreach ($byFolder as $folder => $count) {
    echo "  {$folder}: {$count}\n";
}
echo "\nTotal: ".count($found)."\n";

if (! $delete) {
    exit(0);
}

$byFile = [];
foreach ($found as $test) {
    $byFile[$test['path']][] = $test['name'];
}
foreach ($byFile as $path => $names) {
    $code = (string) file_get_contents($path);
    preg_match_all("/#\\[DataProvider\\('([A-Za-z0-9_]+)'\\)\\]/", $code, $dataSets);
    $code = (static function (string $code, array $names, array $dataSets) use ($parser, $finder): string {
        // Each method is cut from its doc comment or first attribute to its closing brace, with the blank line after it.
        $cut = static function (string $code, ClassMethod|ClassConst $node): string {
            $lines = explode("\n", $code);
            $start = $node->getStartLine();
            foreach ($node->attrGroups as $group) {
                $start = min($start, $group->getStartLine());
            }
            $comment = $node->getDocComment();
            if ($comment !== null) {
                $start = min($start, $comment->getStartLine());
            }
            $end = $node->getEndLine();
            if (isset($lines[$end]) && trim($lines[$end]) === '') {
                $end++;
            } elseif (isset($lines[$start - 2]) && trim($lines[$start - 2]) === '') {
                $start--;
            }
            array_splice($lines, $start - 1, $end - $start + 1);

            return implode("\n", $lines);
        };
        $class = static function (string $code) use ($parser, $finder): Class_ {
            $class = $finder->findFirstInstanceOf($parser->parse($code) ?? [], Class_::class);
            if (! $class instanceof Class_) {
                throw new LogicException('A test file holds a class.');
            }

            return $class;
        };
        $methods = array_filter($class($code)->getMethods(), static fn (ClassMethod $method): bool => in_array($method->name->toString(), $names, true));
        usort($methods, static fn (ClassMethod $one, ClassMethod $other): int => $other->getStartLine() <=> $one->getStartLine());
        foreach ($methods as $method) {
            $code = $cut($code, $method);
        }
        // What only the deleted tests named goes with them: a private method or constant, and a method of data sets.
        do {
            $removed = false;
            $members = $class($code)->stmts;
            foreach ($members as $member) {
                // A member is named as `->name(`, `::name`, as a callable `[$this, 'name']`, or as the method of a test's data sets.
                if ($member instanceof ClassMethod && ($member->isPrivate() || in_array($member->name->toString(), $dataSets, true))) {
                    $name = $member->name->toString();
                } elseif ($member instanceof ClassConst && $member->isPrivate() && count($member->consts) === 1) {
                    $name = $member->consts[0]->name->toString();
                } else {
                    continue;
                }
                if (preg_match('/(->|::)'.preg_quote($name, '/').'\b|\$this, \''.preg_quote($name, '/').'\'|DataProvider\(\''.preg_quote($name, '/').'\'\)/', $code) !== 1) {
                    $code = $cut($code, $member);
                    $removed = true;
                    break;
                }
            }
        } while ($removed);

        return $code;
    })($code, $names, $dataSets[1]);
    $left = array_filter((new NodeFinder)->findInstanceOf($parser->parse($code) ?? [], ClassMethod::class), static fn (ClassMethod $method): bool => str_starts_with($method->name->toString(), 'test_'));
    if ($left === []) {
        unlink($path);
        echo 'Deleted '.substr($path, strlen($root) + 1).", which held no other test\n";

        continue;
    }
    file_put_contents($path, $code);
}
