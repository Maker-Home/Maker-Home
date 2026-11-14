<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Models\People\Person;
use App\Support\Audit\Actor;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\DevelopmentSite;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\FrontendFixture;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;

/**
 * `mh db load-samples`: loads the sample data the fixtures build into the database as it stands, for
 * development (docs/codingStandards.md, Containers). `mh db install --load-samples` runs it after a fresh
 * install, and a development database that already exists takes it on its own.
 *
 * The samples are the development frontend's registered client and its integration key, with the values
 * `compose.override.yml` gives the frontend's container ({@see FrontendFixture::development()}), so a
 * person can sign in through the development frontend, and the sample admin ({@see SampleAdminFixture}),
 * who signs in on a developer's machine as `admin` with the password `admin`. Loading them again leaves
 * what is there as it is. They are written as the system's doing at a developer's request, under the
 * cause `sampleData`, because a fresh install has nobody yet to make them for. Refused in production.
 * Where the development site is reached by an address it says so, in one line, and loads the samples all
 * the same: that the site is reached from other machines and the sample admin's password is known to
 * everyone, or that a loopback address cannot be used for signing in ({@see DevelopmentSite::notice()}).
 *
 *     mh db load-samples
 */
#[Signature('mh:db:load-samples')]
#[Description('Load the sample data into the database, for development')]
final class LoadSamplesCommand extends DatabaseCommand
{
    /** What the trail names as the cause of the samples. */
    public const string CAUSE = 'sampleData';

    /**
     * Load the samples.
     *
     * @param  RuntimeEnvironment  $environment  Where this runs.
     * @param  ActorContext  $actors  Sets the system as acting.
     * @param  Container  $container  Makes the fixtures, as the browser stage's fixture address does.
     * @param  DevelopmentSite  $site  The address the development site is reached by, if any.
     */
    public function handle(RuntimeEnvironment $environment, ActorContext $actors, Container $container, DevelopmentSite $site): int
    {
        if ($this->refusedInProduction($environment)) {
            return self::FAILURE;
        }
        $system = new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: self::CAUSE);
        $frontend = $actors->actingAs($system, static fn (): array => $container->make(FrontendFixture::class)->development());
        $admin = $actors->actingAs($system, static fn (): Person => $container->make(SampleAdminFixture::class)->sampleAdmin());

        $this->info('Loaded the sample data.');
        $this->line("The development frontend is registered as the client {$frontend['client']->public_id}, returning to ".implode(' and ', $frontend['client']->redirect_uris).', with its integration key.');
        $this->line("The sample admin {$admin->public_id} signs in with ".SampleAdmin::ADDRESS.', or as '.SampleAdmin::SHORT_NAME.' on a developer\'s machine, with the password '.SampleAdmin::PASSWORD.'.');
        $notice = $site->notice();
        if ($notice !== null) {
            $this->warn($notice);
        }

        return self::SUCCESS;
    }
}
