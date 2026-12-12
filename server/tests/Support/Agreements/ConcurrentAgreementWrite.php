<?php

declare(strict_types=1);

namespace Tests\Support\Agreements;

use App\Contracts\ActorContext;
use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonMerger;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Services\Documents\DocumentRepository;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that makes one write about agreements at the same moment as others, for the tests
 * of writes sent together: several run together against the run's database, each booting the
 * application afresh, so their writes truly meet. Started as `php -r` with the run's environment; once
 * booted, and once it has read the records it names, it says `ready` on a line of its own and waits at
 * the gate, a session lock the test holds, then writes and prints its answer on one line.
 *
 * The writes, each with what it is given and what it prints:
 * - `sign` (person, agreement's document id): the person signs the version the agreement stood at when it
 *   was read, before the gate, for themselves, in a transaction of its own, and it prints the signature's
 *   public id, the refusal's code, or `notFound` where the person was merged away before the signature
 *   could be recorded.
 * - `publish` (agreement's document id): publishes a new version of the agreement, and prints its number.
 * - `clear` (agreement's document id): clears the agreement's signing, and prints `cleared` or the refusal's code.
 * - `merge` (kept, merged): merges the second person into the first, and prints `merged`, or the
 *   refusal's code.
 */
final class ConcurrentAgreementWrite
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $write, array $values, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$write, $values, $gate])).');';
    }

    /**
     * Boot the application, read what the write names, wait at the gate and write.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record named is not there.
     * @throws \LogicException When the write is not one of those above.
     */
    public static function run(string $write, array $values, string $gate): void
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

        $act = match ($write) {
            'sign' => self::signing($app->make(AgreementRepository::class), $app->make(TestAgreements::class), $app->make(ConnectionInterface::class), self::person($values[0]), $values[1]),
            'publish' => self::publishing($app->make(TestAgreements::class), $values[0]),
            'clear' => self::clearing($app->make(DocumentRepository::class), $app->make(TestAgreements::class), $values[0]),
            'merge' => self::merging($app->make(PersonMerger::class), self::person($values[0]), self::person($values[1])),
            default => throw new \LogicException("No such write: {$write}."),
        };

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, $act());
    }

    /**
     * Sign an agreement's current version for a person, as they would themselves.
     *
     * @param  AgreementRepository  $agreements  Records the signature.
     * @param  TestAgreements  $repository  The agreement and its current version.
     * @param  ConnectionInterface  $database  The transaction the signature is recorded in.
     * @param  Person  $person  The person, as read before the gate.
     * @param  string  $documentId  The agreement's document's id.
     * @return \Closure(): string The write, answering what it prints.
     *
     * @throws \RuntimeException When the agreement is not there.
     */
    private static function signing(AgreementRepository $agreements, TestAgreements $repository, ConnectionInterface $database, Person $person, string $documentId): \Closure
    {
        $agreement = $repository->find($documentId) ?? throw new \RuntimeException('No such agreement.');
        $version = $repository->currentVersions([$agreement])[$agreement->id];

        return static function () use ($agreements, $database, $person, $version): string {
            try {
                $signed = $database->transaction(static fn (): AgreementSignature|Refusal => $agreements->recordSignature(new RecordSignatureRequest($version, $person, 'Signed Name', AgreementSigningPlace::Portal)));
            } catch (RecordGone) {
                return 'notFound';
            }

            return $signed instanceof AgreementSignature ? $signed->public_id : $signed->code->value;
        };
    }

    /**
     * Publish a new version of an agreement, as an admin who manages agreements would.
     *
     * @param  TestAgreements  $repository  Publishes it.
     * @param  string  $documentId  The agreement's document's id.
     * @return \Closure(): string The write, answering the number it was published as.
     *
     * @throws \RuntimeException When the agreement is not there.
     */
    private static function publishing(TestAgreements $repository, string $documentId): \Closure
    {
        $agreement = $repository->find($documentId) ?? throw new \RuntimeException('No such agreement.');

        return static fn (): string => (string) $repository->publish($agreement, 'The text published at once.')->number;
    }

    /**
     * Clear the signing of an agreement, as an admin who manages agreements would.
     *
     * @param  DocumentRepository  $documents  Clears it.
     * @param  TestAgreements  $repository  Finds it.
     * @param  string  $documentId  The agreement's document's id.
     * @return \Closure(): string The write, answering `cleared` or the refusal's code.
     *
     * @throws \RuntimeException When the agreement is not there.
     */
    private static function clearing(DocumentRepository $documents, TestAgreements $repository, string $documentId): \Closure
    {
        $agreement = $repository->find($documentId) ?? throw new \RuntimeException('No such agreement.');

        return static function () use ($documents, $agreement): string {
            $cleared = $documents->clearSigning($agreement, null);

            return $cleared instanceof Refusal ? $cleared->code->value : 'cleared';
        };
    }

    /**
     * Merge one person into another.
     *
     * @param  PersonMerger  $merger  The merge.
     * @param  Person  $kept  The person kept.
     * @param  Person  $merged  The person merged away.
     * @return \Closure(): string The write, answering what it prints.
     */
    private static function merging(PersonMerger $merger, Person $kept, Person $merged): \Closure
    {
        return static function () use ($merger, $kept, $merged): string {
            $result = $merger->merge($kept, $merged);

            return $result instanceof Refusal ? $result->code->value : 'merged';
        };
    }

    /**
     * A person, by public id, as the write reads them before it waits.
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
