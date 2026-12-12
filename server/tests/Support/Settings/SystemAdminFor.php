<?php

declare(strict_types=1);

namespace Tests\Support\Settings;

use App\Contracts\ActorContext;
use App\Contracts\Permissions\SystemAdmins;
use App\Models\People\Person;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A system admin on file, made as the people and permissions parts make one, for a test that runs
 * `mh oneoff reencrypt-secrets` with `--for`: the one-off writes only for a person who holds the global
 * admin permission (docs/design.md OPS-31, SEC-29).
 */
final readonly class SystemAdminFor
{
    /**
     * A new person made a system admin.
     *
     * @param  Application  $app  The test's application.
     */
    public static function make(Application $app): Person
    {
        return $app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($app): Person {
            $person = $app->make(PersonFixture::class)->person();
            $app->make(SystemAdmins::class)->grant($person);

            return $person;
        });
    }
}
