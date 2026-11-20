<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventState;
use App\Enums\Files\StoredFileType;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Models\Files\StoredFile;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Events\EventPictureCopy;
use App\Support\Events\EventPictureRefused;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\OpenedFile;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * An event's picture (docs/design.md EVT-38, EVT-15, SEC-17): kept, replaced, removed and given through the
 * stored files exactly as an item's picture is, under the purpose {@see PURPOSE}, whose file belongs to its
 * {@see EventPicture} record, with the same types and limits. A picture's type is decided from its bytes,
 * and its width and height are read from its own header ({@see PictureMeasure}); it is not decoded, so it
 * is kept as it was sent.
 *
 * An event has at most one. A picture set in place of another is a new record with a new id, and the
 * earlier record loses its file and then goes, in the same change, so a picture's bytes never change under
 * its id. Every change takes the event's row for update, as a change of the event does. A canceled event's
 * picture is set no more, but may still be removed, so one that should not be shown can be taken down. A change of a published event's picture is a change of the event, and
 * announces `event.changed` with the field `picture`, which is no move, so nobody registered is told.
 *
 * Each repeat, and an event started from another, begins with a copy of that event's picture, its own
 * record and file: the picture is read once from where it is kept ({@see copyOf()}) and kept again under
 * each new event's record in the change that makes them ({@see giveCopy()}).
 *
 * A picture is not personal data: its purpose names no class of a person and is not kept encrypted. It is
 * given to whoever may read its event whole, and to nobody else. Until the migration that adds its table
 * has run ({@see EventPicturesTable}), no event has one.
 */
final readonly class EventPictures
{
    /** The purpose of the stored files a picture is kept under. */
    public const string PURPOSE = 'eventPicture';

    /** The largest picture taken, in bytes. */
    public const int MAX_BYTES = 10_000_000;

    /** The widest picture taken, in pixels, as its header gives it. */
    public const int MAX_WIDTH = 8192;

    /** The tallest picture taken, in pixels, as its header gives it. */
    public const int MAX_HEIGHT = 8192;

    /** The field a change of the picture names in `event.changed`. */
    public const string FIELD = 'picture';

    /**
     * @param  \Closure(): StoredFiles  $files  Keeps, gives and removes the pictures, made only when a file
     *                                          is asked for, so a part that takes this as it is made never
     *                                          makes the store early.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  HookAnnouncer  $hooks  Announces a published event's change.
     * @param  EventPicturesTable  $table  Whether the table is there yet.
     */
    public function __construct(
        private \Closure $files,
        private ConnectionResolverInterface $connections,
        private HookAnnouncer $hooks,
        private EventPicturesTable $table,
    ) {}

    /**
     * The store of files.
     */
    private function files(): StoredFiles
    {
        return ($this->files)();
    }

    /**
     * The purpose a picture is kept under, which the part declares once: no person's, so no class and
     * no encryption.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, EventPicture::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], self::MAX_BYTES, false);
    }

    /**
     * The largest picture taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files()->largestBytes(self::PURPOSE);
    }

    /**
     * Set an event's picture, in place of the one it had.
     *
     * @param  Event  $event  The event.
     * @param  \SplFileObject  $picture  The picture, read once from its start.
     * @return array{0: EventPicture, 1: StoredFile}|FileRefused|Refusal The picture and its file; refused
     *                                                                   for its type, its size, its width
     *                                                                   and height, or as empty; a refusal
     *                                                                   with code `eventCanceled` for a
     *                                                                   canceled event, or `unavailable`
     *                                                                   when no storage plugin can take it
     *                                                                   now; and nothing changed, no audit
     *                                                                   entry either.
     */
    public function set(Event $event, \SplFileObject $picture): array|FileRefused|Refusal
    {
        $measured = new PictureMeasure(self::MAX_BYTES, self::MAX_WIDTH, self::MAX_HEIGHT)->of($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($event, $picture, $measured): array|Refusal {
                $locked = self::lock($event);
                if ($locked->canceled_at !== null) {
                    return EventBook::canceled();
                }
                $earlier = $this->recordOf($locked);
                // A picture not measured is empty or too large, which the stored files refuse below.
                [$width, $height] = $measured ?? [1, 1];
                $kept = $this->keepFor($locked, $picture, $width, $height);
                if ($earlier !== null) {
                    $this->removeRecord($earlier);
                }
                $this->announce($locked);

                return $kept;
            });
        } catch (EventPictureRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Remove an event's picture: its file, then its record.
     *
     * @param  Event  $event  The event.
     * @return true|Refusal A refusal with code `notFound` where it has none. A canceled event's is removed
     *                      too, and announces nothing, since its listings are canceled already.
     */
    public function remove(Event $event): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event): true|Refusal {
            // A canceled event's picture is still removed, so one that should not be shown can be taken down.
            $locked = self::lock($event);
            $picture = $this->recordOf($locked);
            if ($picture === null) {
                return StandardRefusals::notFound();
            }
            $this->removeRecord($picture);
            $this->announce($locked);

            return true;
        });
    }

    /**
     * An event's picture read once, to be kept again for the events made from it; null where it has none.
     *
     * @param  Event  $event  The event.
     * @return EventPictureCopy|Refusal|null A refusal with code `unavailable` when the plugin that keeps it
     *                                       cannot give it now.
     */
    public function copyOf(Event $event): EventPictureCopy|Refusal|null
    {
        $picture = $this->table->isThere() ? $this->recordOf($event) : null;
        $files = $picture === null ? [] : $this->files()->of(self::PURPOSE, $picture);
        if ($picture === null || $files === []) {
            return null;
        }
        $opened = $this->files()->open(self::PURPOSE, $picture, $files[0]->public_id);
        if ($opened instanceof Refusal) {
            return $opened->code === RefusalCode::NotFound ? null : $opened;
        }

        return new EventPictureCopy(self::held($opened), $picture->width, $picture->height);
    }

    /**
     * Keep a copy of a picture as a new event's own, inside the change that makes the event.
     *
     * @param  Event  $event  The new event, saved.
     * @param  EventPictureCopy  $copy  The picture, as {@see copyOf()} read it.
     *
     * @throws EventPictureRefused When the stored files cannot keep it now, so the whole change is undone.
     */
    public function giveCopy(Event $event, EventPictureCopy $copy): void
    {
        $copy->bytes->rewind();
        $this->keepFor($event, $copy->bytes, $copy->width, $copy->height);
    }

    /**
     * The pictures of events, each with its file, read in two queries.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, array{0: EventPicture, 1: StoredFile}> By event row key; an event with none is
     *                                                           left out.
     */
    public function of(array $eventKeys): array
    {
        if ($eventKeys === [] || ! $this->table->isThere()) {
            return [];
        }
        $pictures = EventPicture::query()->whereIn('event_id', $eventKeys)->get();
        $files = $pictures->isEmpty() ? [] : StoredFile::query()->where('purpose', self::PURPOSE)->whereIn('owner_id', $pictures->modelKeys())->get()->keyBy('owner_id')->all();
        $found = [];
        foreach ($pictures as $picture) {
            if (isset($files[$picture->id])) {
                $found[$picture->event_id] = [$picture, $files[$picture->id]];
            }
        }

        return $found;
    }

    /**
     * An event's picture by its id, or null where it is not the event's picture now: one replaced or
     * removed is not found, as one that never was.
     *
     * @param  Event  $event  The event.
     * @param  string  $publicId  The picture's id.
     */
    public function find(Event $event, string $publicId): ?EventPicture
    {
        return EventPicture::query()->where('event_id', $event->id)->where('public_id', $publicId)->first();
    }

    /**
     * A picture as an answer: the file, with the stored files' own headers.
     *
     * @param  EventPicture  $picture  The picture.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where its file is gone;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(EventPicture $picture): StoredFileDownload|Refusal
    {
        $files = $this->files()->of(self::PURPOSE, $picture);
        if ($files === []) {
            return StandardRefusals::notFound();
        }

        return $this->files()->download(self::PURPOSE, $picture, $files[0]->public_id, 'picture');
    }

    /**
     * Keep a picture under a new record of an event, inside the caller's transaction.
     *
     * @param  Event  $event  The event.
     * @param  \SplFileObject  $picture  The picture, read from its start.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     * @return array{0: EventPicture, 1: StoredFile}
     *
     * @throws EventPictureRefused When the stored files would not keep it, so the change is undone.
     */
    private function keepFor(Event $event, \SplFileObject $picture, int $width, int $height): array
    {
        $record = new EventPicture(['event_id' => $event->id, 'width' => $width, 'height' => $height]);
        $record->save();
        $kept = $this->files()->keep(self::PURPOSE, $record, $picture);
        if (! $kept instanceof StoredFile) {
            // Undone whole, the record and its audit entries with it.
            throw new EventPictureRefused($kept);
        }

        return [$record, $kept];
    }

    /**
     * Remove a picture's file and then its record, inside the caller's transaction.
     *
     * @param  EventPicture  $picture  The picture.
     */
    private function removeRecord(EventPicture $picture): void
    {
        $this->files()->removeAllOf(self::PURPOSE, $picture);
        $picture->delete();
    }

    /**
     * Announce a change of the picture of a published event, inside the change.
     *
     * @param  Event  $event  The event, read under its lock.
     */
    private function announce(Event $event): void
    {
        if ($event->state() === EventState::Published) {
            $this->hooks->announce(HookName::EventChanged, ['eventId' => $event->public_id], [self::FIELD]);
        }
    }

    /**
     * An event's picture record, or null where it has none.
     *
     * @param  Event  $event  The event.
     */
    private function recordOf(Event $event): ?EventPicture
    {
        return EventPicture::query()->where('event_id', $event->id)->first();
    }

    /**
     * An opened picture's bytes, held in a file of the process's own with no name.
     *
     * @param  OpenedFile  $opened  The picture, opened.
     */
    private static function held(OpenedFile $opened): \SplFileObject
    {
        $held = new \SplTempFileObject;
        foreach ($opened->parts() as $part) {
            $held->fwrite($part);
        }
        $held->rewind();

        return $held;
    }

    /**
     * Take an event's row for update, so changes of its picture take turns with changes of the event.
     *
     * @param  Event  $event  The event.
     */
    private static function lock(Event $event): Event
    {
        return Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
    }
}
