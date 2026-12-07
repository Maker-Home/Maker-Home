<?php

/*
 * Finds the tests that give a caller or a key the permission to export personal data,
 * `reports.reportRun.exportPersonalData`, where no assertion of the test depends on it, and lists each grant with
 * its file and line. With --delete it removes them. It is re-runnable: a second run finds nothing.
 *
 * A grant is the permission standing in the list given to a caller, a key or a role: `signedIn([...])`,
 * `admin([...])`, `key([...])`, `give($person, [...])`, `new RoleDefinition($name, [...])`, or the
 * `'permissions' => [...]` of a key made through `/api/v1/integrationKeys`. Two are found.
 *
 * - Every grant in a file that neither runs nor reads a report or an export: no report operation, no
 *   `ReportEngine`, `RunReport` or `ReportExports`, no export, and no mention of the permission outside a grant.
 * - In any file, the grant to the maker of a key, in a list that holds `SystemIntegrationKeyCreate` and the
 *   key's own `...$permissions`, given at once or gathered by a loop: the maker needs only what the key is
 *   given, which the list already holds.
 *
 * php tests/sweepExportGrants.php            List what would be removed
 * php tests/sweepExportGrants.php --delete   Remove it
 */

declare(strict_types=1);

$delete = in_array('--delete', is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], true);
$repository = (string) realpath(__DIR__.'/../..');
$roots = [__DIR__.'/Feature', __DIR__.'/Unit', $repository.'/referenceFrontend/tests'];

// The permission, as the enum case (with or without its value) or as its key.
$token = '/Permission::ReportsReportRunExportPersonalData(?:->value)?|\'reports\.reportRun\.exportPersonalData\'/';
// What running or reading a report or an export looks like, once the grants are taken out.
$reportUse = '/\/api\/v1\/report|reportRuns|reportSchedules|ReportEngine|RunReport|ReportExports|export|\/reports\b/i';
// The text just before a grant's list: a call that gives it, or the permissions of a key being made.
$grantCall = '/(?:->(?:signedIn|signInHolding|admin|key|keyGiven|scheduleKey|give\(\$\w+,)|new RoleDefinition\([^;]*?,)\s*\(?\s*$|\/api\/v1\/integrationKeys\'[^;]*\'permissions\'\s*=>\s*$/';

/**
 * The offset of the `[` that opens the list holding the given offset, or null where none does.
 */
$openingBracket = static function (string $text, int $offset): ?int {
    $depth = 0;
    for ($i = $offset - 1; $i >= 0; $i--) {
        if ($text[$i] === ']') {
            $depth++;
        } elseif ($text[$i] === '[') {
            if ($depth === 0) {
                return $i;
            }
            $depth--;
        } elseif ($text[$i] === ';' || $text[$i] === '{') {
            return null;
        }
    }

    return null;
};

/**
 * The offset of the `]` that closes the list opened at the given offset.
 */
$closingBracket = static function (string $text, int $open): int {
    $depth = 0;
    $length = strlen($text);
    for ($i = $open; $i < $length; $i++) {
        if ($text[$i] === '[') {
            $depth++;
        } elseif ($text[$i] === ']') {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }

    return $length - 1;
};

$found = [];
$kept = [];
foreach ($roots as $root) {
    if (! is_dir($root)) {
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = (string) $file;
        if (! str_ends_with($path, '.php')) {
            continue;
        }
        $text = (string) file_get_contents($path);
        if (preg_match_all($token, $text, $matches, PREG_OFFSET_CAPTURE) === 0) {
            continue;
        }
        $grants = [];
        $other = false;
        foreach ($matches[0] as [$match, $offset]) {
            $open = $openingBracket($text, $offset);
            $list = $open === null ? '' : substr($text, $open, $closingBracket($text, $open) - $open + 1);
            $keyMaker = str_contains($list, 'SystemIntegrationKeyCreate') && str_contains($list, '...$permissions');
            if (! $keyMaker && ($open === null || preg_match($grantCall, substr($text, max(0, $open - 300), min(300, $open))) !== 1)) {
                $other = true;

                continue;
            }
            $grants[] = ['offset' => $offset, 'match' => $match, 'keyMaker' => $keyMaker];
        }
        $readsReports = $other || preg_match($reportUse, (string) preg_replace($token, '', $text)) === 1;
        $removed = array_values(array_filter($grants, static fn (array $grant): bool => ! $readsReports || $grant['keyMaker']));
        if ($removed === []) {
            if ($grants !== []) {
                $kept[] = $path;
            }

            continue;
        }
        foreach ($removed as $grant) {
            $found[] = sprintf('%s:%d%s', substr((string) realpath($path), strlen($repository) + 1), substr_count($text, "\n", 0, $grant['offset']) + 1, $grant['keyMaker'] ? ' (a key\'s maker)' : '');
        }
        if ($delete) {
            // From the last to the first, so each offset still stands.
            foreach (array_reverse($removed) as $grant) {
                $start = $grant['offset'];
                $end = $start + strlen($grant['match']);
                if (preg_match('/\G\s*,\s*/', $text, $after, 0, $end) === 1) {
                    $end += strlen($after[0]);
                } elseif (preg_match('/,\s*$/', substr($text, 0, $start), $before) === 1) {
                    $start -= strlen($before[0]);
                }
                $text = substr($text, 0, $start).substr($text, $end);
            }
            file_put_contents($path, $text);
        }
    }
}

sort($found);
foreach ($found as $line) {
    echo $line, "\n";
}
echo sprintf('%d grant%s %s.', count($found), count($found) === 1 ? '' : 's', $delete ? 'removed' : 'would be removed'), "\n";
