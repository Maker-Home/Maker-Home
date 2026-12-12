<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonMerger;
use App\Contracts\SettingsReader;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginFolders;
use App\Support\Audit\RecordGone;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FilesSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\NullLogger;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that keeps a file for a person, merges a person into another, or deletes a
 * person, at the same moment as another, for the tests of things sent together: each boots the
 * application afresh against the run's database, so their writes truly meet. Started as `php -r` with
 * the run's environment; once booted it says `ready` on a line of its own and waits at its gate, a
 * session lock the test holds. A keep then says `held` once its file is put and its record written, and
 * waits at a second gate with its change still open, so the test decides when it commits; then it
 * prints what it was answered: `kept`, or `recordGone` where the person was merged or deleted first. A
 * merge prints `merged`; a delete prints `deleted`, or `refused` where the person holds a file.
 */
final class ConcurrentFileKeep
{
    /** The purpose the keeping process keeps for, declared as the files part's tests declare it. */
    public const string PURPOSE = 'testPictures';

    /**
     * The `php -r` code that starts one that keeps a picture.
     *
     * @param  string  $pluginRoot  The folder that holds the test's plugin folders.
     * @param  string  $pluginId  The id of the storage plugin new files go to.
     * @param  string  $personId  The public id of the person.
     * @param  string  $picture  The picture, in hex.
     * @param  string  $gate  The session lock to wait at before keeping.
     * @param  string  $commitGate  The session lock to wait at before committing.
     */
    public static function keepCommand(string $pluginRoot, string $pluginId, string $personId, string $picture, string $gate, string $commitGate): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::runKeep('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$pluginRoot, $pluginId, $personId, $picture, $gate, $commitGate])).');';
    }

    /**
     * The `php -r` code that starts one that merges a person into another.
     *
     * @param  string  $keptId  The public id of the person kept.
     * @param  string  $mergedId  The public id of the person merged into them.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function mergeCommand(string $keptId, string $mergedId, string $gate): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::runMerge('.var_export($keptId, true).', '.var_export($mergedId, true).', '.var_export($gate, true).');';
    }

    /**
     * The `php -r` code that starts one that deletes a person, their contact points first.
     *
     * @param  string  $personId  The public id of the person.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function deleteCommand(string $personId, string $gate): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::runDelete('.var_export($personId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application with the test's storage plugin and purpose, wait at the gate, keep the
     * picture, say so, and commit once the second gate opens.
     *
     * @param  string  $pluginRoot  The folder that holds the test's plugin folders.
     * @param  string  $pluginId  The id of the storage plugin new files go to.
     * @param  string  $personId  The public id of the person.
     * @param  string  $picture  The picture, in hex.
     * @param  string  $gate  The session lock to wait at before keeping.
     * @param  string  $commitGate  The session lock to wait at before committing.
     *
     * @throws \RuntimeException When a gate did not open within a minute, the person is not there or the
     *                           file was refused.
     */
    public static function runKeep(string $pluginRoot, string $pluginId, string $personId, string $picture, string $gate, string $commitGate): void
    {
        $app = self::booted();
        $app->instance(PluginFolders::class, new PluginFolders([$pluginRoot], new NullLogger));
        $values = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings([...$values, FilesSettings::PLUGIN => $pluginId]));
        $person = self::person($personId);
        $files = $app->make(StoredFiles::class);
        $bytes = (string) hex2bin($picture);
        self::waitAt($app, $gate);
        try {
            $app->make(ConnectionInterface::class)->transaction(static function () use ($app, $files, $person, $bytes, $commitGate): void {
                $content = new \SplFileObject('php://temp', 'w+b');
                $content->fwrite($bytes);
                $content->rewind();
                $kept = $files->keep(self::PURPOSE, $person, $content);
                if (! $kept instanceof StoredFile) {
                    throw new \RuntimeException('The file was refused.');
                }
                self::say("held\n");
                self::waitAt($app, $commitGate, false);
            });
        } catch (RecordGone) {
            self::say('recordGone');

            return;
        }
        self::say('kept');
    }

    /**
     * Boot the application, wait at the gate and merge the two people.
     *
     * @param  string  $keptId  The public id of the person kept.
     * @param  string  $mergedId  The public id of the person merged into them.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a person is not there.
     */
    public static function runMerge(string $keptId, string $mergedId, string $gate): void
    {
        $app = self::booted();
        $kept = self::person($keptId);
        $merged = self::person($mergedId);
        self::waitAt($app, $gate);
        $result = $app->make(PersonMerger::class)->merge($kept, $merged);
        self::say($result instanceof Refusal ? $result->code->value : 'merged');
    }

    /**
     * Boot the application, wait at the gate and delete the person, their contact points first.
     *
     * @param  string  $personId  The public id of the person.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the person is not there.
     */
    public static function runDelete(string $personId, string $gate): void
    {
        $app = self::booted();
        $person = self::person($personId);
        self::waitAt($app, $gate);
        try {
            $app->make(ConnectionInterface::class)->transaction(static function () use ($person): void {
                foreach ((new ContactPoint)->newQuery()->where('person_id', $person->id)->get() as $point) {
                    $point->delete();
                }
                $person->delete();
            });
        } catch (\LogicException) {
            self::say('refused');

            return;
        }
        self::say('deleted');
    }

    /**
     * The application, booted afresh, with a person acting and the test's purpose declared.
     */
    private static function booted(): Application
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        // Every process knows the purpose, as every process knows the purposes the parts declare.
        $app->make(FilePurposes::class)->declare(new FilePurpose(self::PURPOSE, Person::class, [StoredFileType::Png], 300_000, false));

        return $app;
    }

    /**
     * A person by their public id.
     *
     * @param  string  $personId  The public id.
     *
     * @throws \RuntimeException When there is no such person.
     */
    private static function person(string $personId): Person
    {
        return (new Person)->newQuery()->where('public_id', $personId)->first() ?? throw new \RuntimeException('No such person.');
    }

    /**
     * Say something on the standard output, at once.
     *
     * @param  string  $text  What to say.
     */
    private static function say(string $text): void
    {
        fwrite(STDOUT, $text);
        fflush(STDOUT);
    }

    /**
     * Say `ready` where asked, then wait at a gate until the test opens it.
     *
     * @param  Application  $app  The application.
     * @param  string  $gate  The session lock to wait at.
     * @param  bool  $ready  Whether to say `ready` first.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    private static function waitAt(Application $app, string $gate, bool $ready = true): void
    {
        $locks = $app->make(NamedLock::class);
        if ($ready) {
            self::say("ready\n");
        }
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
    }
}
