<?php

/*
 * The starting roles (docs/design.md PRM-3, question 52's recommendation): made once, as ordinary
 * audited roles, through the permissions part's own service and under the system as the actor, so they
 * are changed and retired later like any other. The service makes them only into a system that has
 * never had a role, so running this again makes nothing.
 */

declare(strict_types=1);

use App\Services\Permissions\StartingRoleSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Make the starting roles.
     */
    public function up(): void
    {
        app(StartingRoleSeeder::class)->seed();
    }
};
