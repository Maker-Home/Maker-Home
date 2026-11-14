<?php

/*
 * The frontend's service providers: every app/Providers/*ServiceProvider.php, in name order.
 *
 * A part adds its service provider by adding the file; nobody edits this list. An admin
 * screen's package adds its menu entry in its own service provider (App\Support\Admin\AdminMenu).
 */

declare(strict_types=1);

$serviceProviders = [];
foreach (glob(__DIR__.'/../app/Providers/*ServiceProvider.php') ?: [] as $file) {
    $serviceProviders[] = 'App\\Providers\\'.basename($file, '.php');
}
sort($serviceProviders);

return $serviceProviders;
