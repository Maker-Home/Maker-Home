<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonMerger;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\People\PersonPhotos;
use App\Services\People\ProfileFields;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\Files\FilesSettings;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\WebsiteDirectory\ListingChoices;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that makes one write of the directory part at the same moment as a merge, for the
 * tests of writes sent together: several run together against the run's database, each booting the
 * application afresh, so their writes truly meet. Started as `php -r` with the run's environment and
 * the test's store of files; once booted, and once it has read the people it names, it says `ready` on a
 * line of its own and waits at the gate, a session lock the test holds, then writes and prints its
 * answer on one line.
 *
 * The writes, each with what it is given and what it prints:
 * - `choose` (person): the person chooses to be listed, and it prints `chosen` or the refusal's code.
 * - `set` (person, field key, value): the person's value of the field is set, and it prints `set` or the
 *   refusal's code.
 * - `photo` (person): a picture is kept as the person's photo, and it prints `kept` or the refusal's code.
 * - `merge` (kept, merged): merges the second person into the first, keeping the first's sign-in, and
 *   prints `merged`, or the refusal's code.
 */
final class ConcurrentPersonProfileWrite
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $pluginRoot  The folder the test's store of files is read from.
     * @param  string  $storagePluginId  The id of the store of files in use.
     */
    public static function command(string $write, array $values, string $gate, string $pluginRoot, string $storagePluginId): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$write, $values, $gate, $pluginRoot, $storagePluginId])).');';
    }

    /**
     * Boot the application, read what the write names, wait at the gate and write.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $pluginRoot  The folder the test's store of files is read from.
     * @param  string  $storagePluginId  The id of the store of files in use.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a person named is not there.
     * @throws \LogicException When the write is not one of those above.
     */
    public static function run(string $write, array $values, string $gate, string $pluginRoot, string $storagePluginId): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[FilesSettings::PLUGIN] = $storagePluginId;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(PluginFolders::class, new PluginFolders([$pluginRoot], $app->make(LoggerInterface::class)));

        $person = self::person($values[0]);
        $act = match ($write) {
            'choose' => static function () use ($app, $person): string {
                $chosen = $app->make(WebsiteDirectoryListings::class)->choose($person, new ListingChoices(true, false, false, []));

                return $chosen instanceof Refusal ? $chosen->code->value : 'chosen';
            },
            'set' => static function () use ($app, $person, $values): string {
                $set = $app->make(ProfileFields::class)->set($person, [new ProfileFieldValueToSet($values[1], $values[2])], VisibilityClass::cases());

                return $set instanceof Refusal ? $set->code->value : 'set';
            },
            'photo' => static function () use ($app, $person): string {
                $picture = new \SplTempFileObject;
                $picture->fwrite(self::png());
                $picture->rewind();
                $kept = $app->make(PersonPhotos::class)->put($person, $picture);

                return $kept instanceof StoredFile ? 'kept' : ($kept instanceof Refusal ? $kept->code->value : $kept->reason->value);
            },
            'merge' => static function () use ($app, $person, $values): string {
                $answer = $app->make(PersonMerger::class)->merge($person, self::person($values[1]), $person);

                return $answer instanceof Refusal ? $answer->code->value : 'merged';
            },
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
