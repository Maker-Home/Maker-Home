<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\People\PersonMergeResource;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonReadResource;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use App\Support\Audit\RecordGone;
use App\Support\Files\FilesSettings;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that makes one guarded write of a person as the operation makes it, for the tests of
 * writes sent together: the check of the write's `If-Match` first inside the transaction, as the API layer
 * runs it, then the writer; a suspension, a merge or a photo checked as its operation checks it, or a guardian
 * tied or a date of birth given with no check, each printing one word or the refusal's code, and `notFound`
 * for a person found merged away under the locks, as the API answers it.
 *
 * Several run together against the run's database, each booting the application afresh, so their locks truly
 * meet. Started as `php -r` with the run's environment; once booted, and once it has read the people it names,
 * it says `ready` on a line of its own and waits at its first gate, a session lock the test holds; it then
 * opens the transaction, runs the check, says `checked` on a line of its own, waits at its second gate where
 * one is named, writes, commits and prints its answer on one line.
 */
final class ConcurrentPersonWrite
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $write  The write: `suspend` (the check of `suspendPerson`, then the caller suspends the
     *                         person; prints `suspended`), `merge` (the check of `mergePeople`, then the merge;
     *                         prints `merged`), `photo` (the check of `setPersonPhoto`, then a small picture is
     *                         kept as the person's photo through the store the test placed; prints `kept`),
     *                         `guardian` (no check, then the guardian is tied to the person; prints `added`) or
     *                         `dateOfBirth` (no check, then the person gives their own date of birth; prints
     *                         `given`). Each prints the refusal's code instead where it is refused, and `notFound`
     *                         for a person found merged away under the locks.
     * @param  list<string>  $values  What it is given, in order: for `suspend`, the person, the caller's person and
     *                                the caller's sign-in session; for `merge`, the kept person, the merged person,
     *                                the caller's person and the caller's sign-in session; for `photo`, the person,
     *                                the same person as the caller, the caller's sign-in session, the folder of
     *                                plugins and the storage plugin's id; for `guardian`, the person and the
     *                                guardian; for `dateOfBirth`, the person, the same person again and a day
     *                                `Y-m-d`.
     * @param  string  $startGate  The session lock to wait at before the transaction.
     * @param  string  $writeGate  The session lock to wait at between the check and the write; empty for none.
     */
    public static function command(string $write, array $values, string $startGate, string $writeGate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$write, $values, $startGate, $writeGate])).');';
    }

    /**
     * Boot the application, read what the write names, wait at the gates, check and write.
     *
     * @param  string  $write  One of the writes {@see self::command()} names.
     * @param  list<string>  $values  What it is given, in the order {@see self::command()} gives.
     * @param  string  $startGate  The session lock to wait at before the transaction.
     * @param  string  $writeGate  The session lock to wait at between the check and the write; empty for none.
     *
     * @throws \RuntimeException When a gate did not open within a minute, a person named is not there, or the
     *                           check gave the caller no answer.
     * @throws \LogicException When the write is not one {@see self::command()} names.
     */
    public static function run(string $write, array $values, string $startGate, string $writeGate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        if ($write === 'photo') {
            $settings[FilesSettings::PLUGIN] = $values[4];
            $app->instance(PluginFolders::class, new PluginFolders([$values[3]], $app->make(LoggerInterface::class)));
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));

        $person = self::person($values[0]);
        $other = self::person($values[1]);
        $path = new ResolvedPath([PersonReadResource::PARAMETER => $person], [$person->public_id]);
        [$check, $act] = match ($write) {
            'suspend' => [
                static fn (): ?object => $app->make(PersonReadResource::class)->lockAndGet($path, self::caller($values[1], $values[2])),
                static function () use ($app, $person, $other): string {
                    $suspended = $app->make(SuspensionRepository::class)->suspend($person, 'Sent beside another write.', ActedBy::person($other));

                    return $suspended instanceof Refusal ? $suspended->code->value : 'suspended';
                },
            ],
            'merge' => [
                static function () use ($app, $path, $other, $values): ?object {
                    $app->instance('request', Request::create('/', 'POST', ['mergedPersonId' => $other->public_id]));

                    return $app->make(PersonMergeResource::class)->lockAndGet($path, self::caller($values[2], $values[3]));
                },
                static function () use ($app, $person, $other, $values): string {
                    $merged = $app->make(PersonMerger::class)->merge($person, $other, null, self::caller($values[2], $values[3]));

                    return $merged instanceof Refusal ? $merged->code->value : 'merged';
                },
            ],
            'photo' => [
                static fn (): ?object => $app->make(PersonReadResource::class)->lockAndGet($path, self::caller($values[1], $values[2])),
                static function () use ($app, $person): string {
                    $picture = new \SplTempFileObject;
                    $picture->fwrite(self::png());
                    $picture->rewind();
                    $kept = $app->make(PersonPhotos::class)->put($person, $picture);

                    return $kept instanceof StoredFile ? 'kept' : ($kept instanceof Refusal ? $kept->code->value : $kept->reason->value);
                },
            ],
            'guardian' => [
                null,
                static function () use ($app, $person, $other): string {
                    $added = $app->make(GuardianshipRepository::class)->add($other, $person);

                    return $added instanceof Refusal ? $added->code->value : 'added';
                },
            ],
            'dateOfBirth' => [
                null,
                static function () use ($app, $person, $values): string {
                    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $values[2]);
                    if ($day === false) {
                        throw new \RuntimeException('The day the test gave is not one.');
                    }
                    $given = $app->make(PersonRepository::class)->setOwnDateOfBirth($person, $day, static fn (): ?Refusal => null);

                    return $given instanceof Refusal ? $given->code->value : 'given';
                },
            ],
            default => throw new \LogicException("No such write: {$write}."),
        };

        $locks = $app->make(NamedLock::class);
        $wait = static function (string $gate) use ($locks): void {
            if (! $locks->acquireForSession($gate, 60.0)) {
                throw new \RuntimeException('The gate did not open.');
            }
            $locks->releaseForSession($gate);
        };
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        $wait($startGate);
        try {
            $answer = $app->make(ConnectionInterface::class)->transaction(static function () use ($check, $act, $wait, $writeGate): string {
                if ($check !== null && $check() === null) {
                    throw new \RuntimeException('The check gave the caller no answer, so it held nothing.');
                }
                fwrite(STDOUT, "checked\n");
                fflush(STDOUT);
                if ($writeGate !== '') {
                    $wait($writeGate);
                }

                return $act();
            });
        } catch (RecordGone) {
            $answer = 'notFound';
        }
        fwrite(STDOUT, $answer);
    }

    /**
     * A person signed in with a token of everything, in a session the test made for them.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $sessionId  The session's public id.
     *
     * @throws \RuntimeException When an id is not one.
     */
    private static function caller(string $personId, string $sessionId): Caller
    {
        $person = PublicId::fromText($personId);
        $session = PublicId::fromText($sessionId);
        if (! $person instanceof PublicId || ! $session instanceof PublicId) {
            throw new \RuntimeException('An id the test gave is not one.');
        }

        return new Caller(CredentialType::Token, $person, $session, [TokenScope::Everything]);
    }

    /**
     * A small whole PNG picture.
     */
    private static function png(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0\xFF\x80\x00\xFF\x80\x00", 2))).$chunk('IEND', '');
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
