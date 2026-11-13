<?php

/*
 * The server's service providers: every app/Providers/*ServiceProvider.php, in name order.
 *
 * A part adds its provider by adding the file; nobody edits this list (the plan's rule that no file is
 * shared by parallel packages).
 */

declare(strict_types=1);

$providers = [];
foreach (glob(__DIR__.'/../app/Providers/*ServiceProvider.php') ?: [] as $file) {
    $providers[] = 'App\\Providers\\'.basename($file, '.php');
}
sort($providers);

return $providers;
