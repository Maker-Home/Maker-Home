<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\People\Person;
use App\Services\IdentityChecks\LegalNameAcceptance;
use App\Support\ActedBy;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that makes one write of a legal name or one ID check at the same moment as
 * another, for the tests of writes sent together: each boots the application afresh against the run's
 * database, so the two truly meet. Started as `php -r` with the run's environment.
 *
 * The writes, each with what it is given and what it prints:
 * - `check` (person, checker, gate): in one transaction, records a check of a passport with no legal name,
 *   prints `recorded` on a line of its own, and waits at the gate, a session lock the test holds, before
 *   it commits; then prints `committed`.
 * - `change` (person, legal name): prints `ready` on a line of its own, then changes the legal name as the
 *   person would, and prints `written` or the refusal's code.
 * - `correct` (person, legal name, reason, corrector): prints `ready` on a line of its own, then corrects
 *   the legal name with the reason as an admin would, and prints `written` or the refusal's code.
 */
final class ConcurrentLegalNameWrite
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given, in the order above.
     */
    public static function command(string $write, array $values): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($write, true).', '.var_export($values, true).');';
    }

    /**
     * Boot the application and make the write.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a person named is not there.
     * @throws \LogicException When the write is not one of those above.
     */
    public static function run(string $write, array $values): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $person = self::person($values[0]);
        $people = $app->make(PersonRepository::class);

        if ($write === 'check') {
            $checker = self::person($values[1]);
            $locks = $app->make(NamedLock::class);
            $app->make(ConnectionInterface::class)->transaction(static function () use ($app, $person, $checker, $locks, $values): void {
                $app->make(LegalNameAcceptance::class)->record($person, IdentityDocumentType::Passport, ActedBy::person($checker), null);
                fwrite(STDOUT, "recorded\n");
                fflush(STDOUT);
                if (! $locks->acquireForSession($values[2], 60.0)) {
                    throw new \RuntimeException('The gate did not open.');
                }
                $locks->releaseForSession($values[2]);
            });
            fwrite(STDOUT, 'committed');

            return;
        }
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        $result = match ($write) {
            'change' => $people->updateDetails($person, new UpdateDetailsRequest(legalName: $values[1])),
            'correct' => $people->correctLegalName($person, $values[1], $values[2], self::person($values[3])->publicId()),
            default => throw new \LogicException("No such write: {$write}."),
        };
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'written');
    }

    /**
     * A person by their public id.
     *
     * @param  string  $publicId  The id.
     *
     * @throws \RuntimeException When nobody has it.
     */
    private static function person(string $publicId): Person
    {
        return (new Person)->newQuery()->where('public_id', $publicId)->first() ?? throw new \RuntimeException('No such person.');
    }
}
