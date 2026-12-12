<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\NamedLock;
use App\Contracts\People\GravatarLookup;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\ContactPointType;
use App\Enums\SettingType;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonGravatar;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\SettingDeclaration;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * A person's Gravatar, kept as a picture of theirs where they gave no photo (docs/design.md MEM-13,
 * SEC-65). Part of the system, not a plugin: the server looks it up, keeps it and serves it as a photo,
 * and no browser calls the service.
 *
 * A run, every ten minutes and never in a request, works out from what is on file who is due and asks
 * {@see GravatarLookup} for each, at most {@see MOST_PER_RUN} a run. A person is asked while the setting
 * {@see ENABLED_SETTING} and their own switch, `use_gravatar`, are on, they were not merged into another,
 * the address their messages go to is known to be theirs (their sign-in address, or one confirmed by its
 * link or brought by the import), and they gave no photo of their own. They are due with no lookup on
 * record, with one of another address, or with one older than {@see KEPT_DAYS} days. Only the SHA-256 of
 * the trimmed, lower-cased address is asked, worked out by the database, so the address itself is never
 * read here, logged or sent. Who was asked is logged as a count alone.
 *
 * What comes back is held to the photo's own checks before anything is kept: its width and height read
 * from its header, its size, and the type the stored files read from its bytes, under the purpose
 * {@see PURPOSE}, with the photo's types, limits, encryption and class. A picture that fails them is kept
 * as no picture. A picture's file is replaced only where its SHA-256 differs, so when it was kept moves
 * only when the picture does. Any answer but a picture or none writes nothing and ends the run. A run
 * holds a named lock while it is at work, and a second run that finds it held asks nobody.
 *
 * A lookup is kept while the person still may be asked but for a photo of their own, which takes its
 * place, so removing the photo gives the Gravatar back at once. Each run first removes, file first, the
 * lookups of everyone else: a merged person, an address no longer known to be theirs, the switch off, or
 * everyone while the setting is off. The reads stop at once in those last two cases.
 */
final readonly class PersonGravatars
{
    /** The purpose of the stored files a picture is kept under. */
    public const string PURPOSE = 'personGravatar';

    /** The setting: whether pictures are looked up from Gravatar at all. */
    public const string ENABLED_SETTING = 'gravatarEnabled';

    /** The most lookups one run makes. */
    public const int MOST_PER_RUN = 50;

    /** How long a picture, or the answer that there is none, is kept before it is asked again, in days. */
    public const int KEPT_DAYS = 7;

    /** The named lock a run holds while it is at work. */
    public const string RUN_LOCK = 'people.gravatars.run';

    /** The SHA-256, in hex, of the trimmed, lower-cased address of the contact point `cp`, as the service asks it. */
    private const string HASH_OF_ADDRESS = "encode(sha256(convert_to(lower(btrim(cp.value)), 'UTF8')), 'hex')";

    /**
     * @param  StoredFiles  $files  Keeps, gives and removes the picture.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  SettingsReader  $settings  Whether the setting is on.
     * @param  GravatarLookup  $lookup  Asks the service.
     * @param  NamedLock  $locks  Keeps a second run out while one is at work.
     * @param  ClockInterface  $clock  When a lookup is made, and which are old.
     * @param  StandingPeople  $standing  Holds the person's row as every write of the person does.
     * @param  LoggerInterface  $log  The log, which names nobody.
     */
    public function __construct(
        private StoredFiles $files,
        private ConnectionResolverInterface $connections,
        private SettingsReader $settings,
        private GravatarLookup $lookup,
        private NamedLock $locks,
        private ClockInterface $clock,
        private StandingPeople $standing,
        private LoggerInterface $log,
    ) {}

    /**
     * The purpose a picture is kept under, with the photo's types, size, encryption and class.
     */
    public static function purpose(): FilePurpose
    {
        $given = PersonPhotos::purpose();

        return new FilePurpose(self::PURPOSE, PersonGravatar::class, $given->types, $given->maxBytes, true, VisibilityClass::Profile);
    }

    /**
     * The setting, on until an admin turns it off.
     */
    public static function declaration(): SettingDeclaration
    {
        return new SettingDeclaration(self::ENABLED_SETTING, SettingType::Boolean, true);
    }

    /**
     * Whether pictures are looked up and given now, as the setting says.
     */
    public function enabled(): bool
    {
        return $this->settings->boolean(self::ENABLED_SETTING);
    }

    /**
     * When the Gravatar each of some people is shown by was kept: those with a picture on file whose switch
     * is on, while the setting is on. A photo of their own takes its place, which the caller decides.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, \DateTimeImmutable> By the row keys of those who have one.
     */
    public function keptAt(array $personKeys): array
    {
        if ($personKeys === [] || ! $this->enabled()) {
            return [];
        }
        $kept = [];
        $rows = $this->connections->connection()->table('person_gravatars as g')
            ->join('people as p', static function (JoinClause $join): void {
                $join->on('p.id', '=', 'g.person_id')->where('p.use_gravatar', true);
            })
            ->join('stored_files as f', static function (JoinClause $join): void {
                $join->on('f.owner_id', '=', 'g.id')->where('f.purpose', self::PURPOSE);
            })
            ->whereIn('g.person_id', $personKeys)
            ->get(['g.person_id', 'f.created_at']);
        foreach ($rows as $row) {
            $kept[(int) $row->person_id] = new \DateTimeImmutable((string) $row->created_at);
        }

        return $kept;
    }

    /**
     * A person's Gravatar as an answer: an attachment that must not be stored.
     *
     * @param  Person  $person  The person.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where none is given of them;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(Person $person): StoredFileDownload|Refusal
    {
        $row = ! $this->enabled() || ! $person->use_gravatar ? null : PersonGravatar::query()->where('person_id', $person->id)->first();
        $file = $row === null ? null : $this->fileOf($row);
        if ($row === null || $file === null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $row, $file->public_id, 'photo');
    }

    /**
     * Remove a lookup's file and then the lookup, inside the caller's transaction: for a merge, which
     * never moves one.
     *
     * @param  PersonGravatar  $row  The lookup.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function removeRecord(PersonGravatar $row): void
    {
        $this->files->removeAllOf(self::PURPOSE, $row);
        $row->delete();
    }

    /**
     * The run: remove the lookups of people who may no longer be asked, then ask about those due.
     *
     * @return ?int How many people were asked about; null when another run is at work, and nobody was.
     */
    public function lookUpDue(): ?int
    {
        if (! $this->locks->acquireForSession(self::RUN_LOCK, 0)) {
            $this->log->info('Another run of the Gravatar lookups is at work, so this one asks nobody');

            return null;
        }
        try {
            $removed = $this->removeLapsed();
            if ($removed > 0) {
                $this->log->info('Gravatar pictures removed of people no longer looked up', ['people' => $removed]);
            }

            return $this->enabled() ? $this->askDue() : 0;
        } finally {
            $this->locks->releaseForSession(self::RUN_LOCK);
        }
    }

    /**
     * Ask about the people due, until the run's most or the first answer that is neither a picture nor none.
     *
     * @return int How many were asked about and answered.
     */
    private function askDue(): int
    {
        $old = $this->clock->now()->modify('-'.self::KEPT_DAYS.' days');
        $due = $this->mayBeAsked()
            ->whereNotExists(static function (Builder $photo): void {
                $photo->selectRaw('1')->from('person_photos')->whereColumn('person_photos.person_id', 'p.id');
            })
            ->leftJoin('person_gravatars as g', 'g.person_id', '=', 'p.id')
            ->where(static function (Builder $where) use ($old): void {
                $where->whereNull('g.id')
                    ->orWhereRaw('g.address_hash <> '.self::HASH_OF_ADDRESS)
                    ->orWhere('g.checked_at', '<', $old->format('Y-m-d H:i:s.uP'));
            })
            // A person not yet asked, or asked by another address, comes first, the newest first; then the oldest lookup.
            ->orderByRaw('(g.id IS NULL OR g.address_hash <> '.self::HASH_OF_ADDRESS.') DESC')
            ->orderByRaw('g.checked_at ASC NULLS FIRST')
            ->orderByDesc('p.id')
            ->limit(self::MOST_PER_RUN)
            ->get(['p.id', $this->connections->connection()->raw(self::HASH_OF_ADDRESS.' AS address_hash')]);
        $asked = 0;
        foreach ($due as $row) {
            $hash = (string) $row->address_hash;
            $answer = $this->lookup->getPicture($hash);
            if ($answer instanceof Refusal) {
                $this->log->warning('Gravatar gave no answer that can be kept, so this run asks nobody more', ['code' => $answer->code->value]);

                break;
            }
            $kept = $this->keep((int) $row->id, $hash, $answer);
            if ($kept instanceof Refusal) {
                $this->log->warning('A picture from Gravatar cannot be kept now, so this run asks nobody more', ['code' => $kept->code->value]);

                break;
            }
            $asked++;
        }
        if ($asked > 0) {
            $this->log->info('People asked about at Gravatar', ['people' => $asked]);
        }

        return $asked;
    }

    /**
     * Keep what the service answered for a person, under a lock on the person: the picture where it passes
     * the photo's checks, else the answer that there is none.
     *
     * @param  int  $personKey  The person's row key.
     * @param  string  $hash  The hash that was asked.
     * @param  ?string  $picture  The bytes the service sent; null for none.
     * @return true|Refusal A refusal with code `unavailable` when no storage plugin can keep the picture now, and nothing changed.
     */
    private function keep(int $personKey, string $hash, ?string $picture): true|Refusal
    {
        $file = $picture === null ? null : self::checked($picture);

        return $this->connections->connection()->transaction(function () use ($personKey, $hash, $file): true|Refusal {
            $person = Person::query()->whereKey($personKey)->first();
            if ($person === null || ! $this->standing->stands($person)) {
                return true;
            }
            $row = PersonGravatar::query()->where('person_id', $personKey)->first();
            $made = $row === null;
            $now = $this->clock->now();
            if ($row === null) {
                $row = new PersonGravatar(['person_id' => $personKey, 'address_hash' => $hash, 'picture_sha256' => null, 'checked_at' => $now]);
                $row->save();
            }
            $earlier = $this->files->of(self::PURPOSE, $row);
            $sha = null;
            if ($file !== null) {
                $sha = hash('sha256', $file['bytes']);
                if ($sha !== $row->picture_sha256 || $earlier === []) {
                    $kept = $this->files->keep(self::PURPOSE, $row, $file['file']);
                    if ($kept instanceof Refusal) {
                        if ($made) {
                            $row->delete();
                        }

                        return $kept;
                    }
                    if ($kept instanceof StoredFile) {
                        foreach ($earlier as $replaced) {
                            $this->files->remove(self::PURPOSE, $row, $replaced->public_id);
                        }
                    } else {
                        // The stored files refused it for its type: no picture.
                        $sha = null;
                    }
                }
            }
            if ($sha === null) {
                $this->files->removeAllOf(self::PURPOSE, $row);
            }
            $row->address_hash = $hash;
            $row->picture_sha256 = $sha;
            $row->checked_at = CarbonImmutable::instance($now);
            $row->save();

            return true;
        });
    }

    /**
     * A picture held to the photo's own width, height and size, as a file to keep; null for one that fails them.
     *
     * @param  string  $picture  The bytes the service sent.
     * @return ?array{bytes: string, file: \SplFileObject}
     */
    private static function checked(string $picture): ?array
    {
        $file = new \SplTempFileObject;
        $file->fwrite($picture);
        $file->rewind();
        $measured = new PictureMeasure(PersonPhotos::MAX_BYTES, PersonPhotos::MAX_WIDTH, PersonPhotos::MAX_HEIGHT)->of($file);

        return is_array($measured) ? ['bytes' => $picture, 'file' => $file] : null;
    }

    /**
     * Remove, file first, the lookup of everyone who may no longer be asked: all of them while the setting is off.
     *
     * @return int How many were removed.
     */
    private function removeLapsed(): int
    {
        $query = PersonGravatar::query()->orderBy('id');
        if ($this->enabled()) {
            $query->whereNotIn('person_id', $this->mayBeAsked()->select('p.id'));
        }
        $removed = 0;
        foreach ($query->get() as $row) {
            $this->connections->connection()->transaction(function () use ($row): void {
                $this->removeRecord($row);
            });
            $removed++;
        }

        return $removed;
    }

    /**
     * The people who may be asked about, but for a photo of their own, each with the contact point `cp` their
     * messages go to: their switch on, not merged, and that address known to be theirs.
     */
    private function mayBeAsked(): Builder
    {
        return $this->connections->connection()->table('people as p')
            ->join('contact_points as cp', static function (JoinClause $join): void {
                $join->on('cp.person_id', '=', 'p.id')->where('cp.type', ContactPointType::Email->value)->where('cp.for_messages', true);
            })
            ->whereNull('p.merged_into_person_id')
            ->where('p.use_gravatar', true)
            ->where(static function (Builder $known): void {
                $known->where('cp.for_sign_in', true)->orWhereNotNull('cp.confirmed_at');
            });
    }

    /**
     * The file of a lookup, or null where the service had none.
     *
     * @param  PersonGravatar  $row  The lookup.
     */
    private function fileOf(PersonGravatar $row): ?StoredFile
    {
        $files = $this->files->of(self::PURPOSE, $row);

        return $files === [] ? null : $files[count($files) - 1];
    }
}
