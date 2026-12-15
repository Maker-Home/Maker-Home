<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\EnvironmentName;
use App\Models\People\Person;
use App\Support\Audit\Actor;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\DevelopmentSite;
use App\Support\Refusal;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\FrontendFixture;
use Database\Fixtures\SampleAdminFixture;
use Database\Fixtures\Samples\ChapterCount;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetLoader;
use Database\Fixtures\Samples\SampleSize;
use Database\Fixtures\SessionPassBenchFixture;
use Database\Fixtures\SessionPassSampleFixture;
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
 * who signs in on a developer's machine as `admin` with the password `admin`, and the second sample
 * sign-in, who holds the Membership role alone and signs in as `membership` with the password
 * `membership`, made with the people of the sample set. The key passes on sign-ins
 * (API-13), which the command says in one line each time, since its text is known to everyone; where the
 * development key from before that still worked it is revoked, and the command says so and that the
 * frontend's container must be made again to read the new one. Loading them again leaves what is there
 * as it is; where the development frontend's client was removed or its key revoked on the screens, it
 * stops, loads nothing and says what to run instead. They are written as the system's doing at a developer's request, under the
 * cause `sampleData`, because a fresh install has nobody yet to make them for. Refused in production.
 * Once the development frontend's client stands, it loads the sample set, styled after the organization
 * ({@see SampleSetLoader}): the whole set on a developer's machine and the small one in a test run, so the
 * commands the tests run stay quick. It prints each chapter's count and its seconds, then the total, and
 * beside the sample admin names the six sample people who sign in, with the sample admin's password. It
 * names the sample reader's key and codes, the sample session pass ({@see SessionPassSampleFixture}) and the
 * session pass to try at the bench reader ({@see SessionPassBenchFixture}).
 * A step of a chapter that fails is undone and the load goes on with the rest; at the end the command says,
 * in a line each, which step failed and why, and fails.
 * Where the site is reached from other machines it warns, after the site's own notices, that their
 * password is known to everyone, as it is for the sample admin.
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
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        $frontend = $actors->actingAs($system, static fn (): array|Refusal => $container->make(FrontendFixture::class)->development());
        if ($frontend instanceof Refusal) {
            $this->error($frontend->message.' Nothing was loaded.');

            return self::FAILURE;
        }
        $size = $environment->name === EnvironmentName::Testing ? SampleSize::small() : SampleSize::whole();
        $began = hrtime(true);
        $counts = $actors->actingAs($system, static fn (): array => $container->make(SampleSetLoader::class)->load($size));
        $troubles = [];
        foreach ($counts as $count) {
            $this->line(sprintf('Sample %s: %d made, in %.1f seconds.', $count->words, $count->made, $count->seconds));
            foreach ($count->troubles as $trouble) {
                $troubles[] = "Sample {$count->words}: a step failed and was undone, and the load went on: {$trouble}";
            }
        }
        $this->line(sprintf('The sample set loaded in %.1f seconds, %d made in all.', (hrtime(true) - $began) / 1e9, array_sum(array_map(static fn (ChapterCount $count): int => $count->made, $counts))));
        $signers = implode(', ', array_map(static fn (SamplePerson $person): string => $person->name().' ('.$person->email().')', array_values(array_filter(SampleRoster::of($size), static fn (SamplePerson $person): bool => $person->signsIn))));
        $admin = $actors->actingAs($system, static fn (): Person => $container->make(SampleAdminFixture::class)->sampleAdmin());

        $this->info('Loaded the sample data.');
        $this->line("The development frontend is registered as the client {$frontend['client']->public_id}, returning to ".implode(' and ', $frontend['client']->redirect_uris).', with its integration key.');
        $this->line('The development frontend\'s key passes on sign-ins: whoever reaches this server can sign people in through the operations of a first-party frontend with it, since its text is in the repository.');
        if ($frontend['revoked'] !== null) {
            $this->warn("Revoked the development frontend's earlier key {$frontend['revoked']->short_code}, which could not pass on sign-ins: make the frontend's container again (docker compose up -d mh-frontend) so it is given the new one.");
        }
        $this->line("The sample admin {$admin->public_id} signs in with ".SampleAdmin::ADDRESS.', or as '.SampleAdmin::SHORT_NAME.' on a developer\'s machine, with the password '.SampleAdmin::PASSWORD.'.');
        $this->line('The second sample sign-in, who holds the Membership role alone, signs in with '.SampleAdmin::MEMBERSHIP_ADDRESS.', or as '.SampleAdmin::MEMBERSHIP_SHORT_NAME.' on a developer\'s machine, with the password '.SampleAdmin::MEMBERSHIP_PASSWORD.'.');
        $this->line("The sample people {$signers} sign in with the password ".SamplePerson::SIGN_IN_PASSWORD.'.');
        foreach ($actors->actingAs($system, static fn (): array => $container->make(AccessBenchFixture::class)->bench()) as $line) {
            $this->line($line);
        }
        foreach ($actors->actingAs($system, static fn (): array => $container->make(SessionPassSampleFixture::class)->sample()) as $line) {
            $this->line($line);
        }
        foreach ($actors->actingAs($system, static fn (): array => $container->make(SessionPassBenchFixture::class)->sample()) as $line) {
            $this->line($line);
        }
        foreach ($site->notices() as $notice) {
            $this->warn($notice);
        }
        if ($site->signInAddresses() !== []) {
            $this->warn("Anyone who reaches this site can also sign in as the sample people {$signers}, since their password is known to everyone too.");
        }
        foreach ($troubles as $trouble) {
            $this->error($trouble);
        }

        return $troubles === [] ? self::SUCCESS : self::FAILURE;
    }
}
