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
use App\Support\Refusal;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\AccessBenchFixture;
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
 * who signs in on a developer's machine as `admin` with the password `admin`. The key passes on sign-ins
 * (API-13), which the command says in one line each time, since its text is known to everyone; where the
 * development key from before that still worked it is revoked, and the command says so and that the
 * frontend's container must be made again to read the new one. Loading them again leaves what is there
 * as it is; where the development frontend's client was removed or its key revoked on the screens, it
 * stops, loads nothing and says what to run instead. They are written as the system's doing at a developer's request, under the
 * cause `sampleData`, because a fresh install has nobody yet to make them for. Refused in production.
 * Where the development site is reached by an address it says so, in one line, and loads the samples all
 * the same: that the site is reached from other machines, naming each address, and the sample admin's
 * password is known to everyone; and in a line each, that a loopback address cannot be used for signing
 * in, or that the second address cannot be used as it is given ({@see DevelopmentSite::notices()}).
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
     * @param  DevelopmentSite  $site  The addresses the development site is reached by, if any.
     */
    public function handle(RuntimeEnvironment $environment, ActorContext $actors, Container $container, DevelopmentSite $site): int
    {
        if ($this->refusedInProduction($environment)) {
            return self::FAILURE;
        }
        $system = new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: self::CAUSE);
        $frontend = $actors->actingAs($system, static fn (): array|Refusal => $container->make(FrontendFixture::class)->development());
        if ($frontend instanceof Refusal) {
            $this->error($frontend->message.' Nothing was loaded.');

            return self::FAILURE;
        }
        $admin = $actors->actingAs($system, static fn (): Person => $container->make(SampleAdminFixture::class)->sampleAdmin());

        $this->info('Loaded the sample data.');
        $this->line("The development frontend is registered as the client {$frontend['client']->public_id}, returning to ".implode(' and ', $frontend['client']->redirect_uris).', with its integration key.');
        $this->line('The development frontend\'s key passes on sign-ins: whoever reaches this server can sign people in through the operations of a first-party frontend with it, since its text is in the repository.');
        if ($frontend['revoked'] !== null) {
            $this->warn("Revoked the development frontend's earlier key {$frontend['revoked']->short_code}, which could not pass on sign-ins: make the frontend's container again (docker compose up -d mh-frontend) so it is given the new one.");
        }
        $this->line("The sample admin {$admin->public_id} signs in with ".SampleAdmin::ADDRESS.', or as '.SampleAdmin::SHORT_NAME.' on a developer\'s machine, with the password '.SampleAdmin::PASSWORD.'.');
        foreach ($actors->actingAs($system, static fn (): array => $container->make(AccessBenchFixture::class)->bench()) as $line) {
            $this->line($line);
        }
        foreach ($site->notices() as $notice) {
            $this->warn($notice);
        }

        return self::SUCCESS;
    }
}
