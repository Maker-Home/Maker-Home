<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Items\Item;
use App\Models\Items\ItemPicture;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Items\PictureRefused;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * An item's pictures (docs/design.md SVC-1, POR-20, SEC-17): kept, ordered, removed and given through the
 * stored files exactly as a person's photo is, under the purpose {@see PURPOSE}, whose files belong to
 * their {@see ItemPicture} record. A picture's type is decided from its bytes, and its width and height are
 * read from its own header ({@see PictureMeasure}); it is not decoded, so it is kept as it was sent.
 *
 * An item has at most {@see MOST} pictures, in an order the admin sets, the first the one the Store shows.
 * Every change takes the item's row for update, as a change of the item does, so the count that guards
 * the limit is taken where it cannot be raced. A picture removed loses its file first and then its record,
 * since a record that holds a file is never deleted, and the pictures after it move up.
 *
 * A picture is not personal data: its purpose names no class of a person and is not kept encrypted, as a
 * page's files are not. It is given to whoever may read its item, and to nobody else.
 */
final readonly class ItemPictures
{
    /** The purpose of the stored files a picture is kept under. */
    public const string PURPOSE = 'itemPicture';

    /** The most pictures an item has. */
    public const int MOST = 6;

    /** The largest picture taken, in bytes. */
    public const int MAX_BYTES = 10_000_000;

    /** The widest picture taken, in pixels, as its header gives it. */
    public const int MAX_WIDTH = 8192;

    /** The tallest picture taken, in pixels, as its header gives it. */
    public const int MAX_HEIGHT = 8192;

    /**
     * @param  StoredFiles  $files  Keeps, gives and removes the pictures.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     */
    public function __construct(
        private StoredFiles $files,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The purpose a picture is kept under, which the part declares once: no person's, so no class and
     * no encryption.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, ItemPicture::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], self::MAX_BYTES, false);
    }

    /**
     * The largest picture taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files->largestBytes(self::PURPOSE);
    }

    /**
     * Add a picture to an item, after the ones it has.
     *
     * @param  Item  $item  The item.
     * @param  \SplFileObject  $picture  The picture, read once from its start.
     * @return array{0: ItemPicture, 1: StoredFile}|FileRefused|Refusal The picture and its file; refused
     *                                                                  for its type, its size, its width and
     *                                                                  height, or as empty; a refusal with
     *                                                                  code `itemPictureLimitReached` where
     *                                                                  the item has six, or `unavailable`
     *                                                                  when no storage plugin can take it
     *                                                                  now; and nothing changed, no
     *                                                                  audit entry either.
     */
    public function add(Item $item, \SplFileObject $picture): array|FileRefused|Refusal
    {
        $measured = new PictureMeasure(self::MAX_BYTES, self::MAX_WIDTH, self::MAX_HEIGHT)->of($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($item, $picture, $measured): array|Refusal {
                self::lock($item);
                $count = ItemPicture::query()->where('item_id', $item->id)->count();
                if ($count >= self::MOST) {
                    return new Refusal(RefusalCode::ItemPictureLimitReached, 'An item has at most six pictures. Remove one before adding another.', 'The item has as many pictures as an item may have, '.self::MOST.'.');
                }
                // A picture not measured is empty or too large, which the stored files refuse below.
                [$width, $height] = $measured ?? [1, 1];
                $record = new ItemPicture(['item_id' => $item->id, 'position' => $count, 'width' => $width, 'height' => $height]);
                $record->save();
                $kept = $this->files->keep(self::PURPOSE, $record, $picture);
                if (! $kept instanceof StoredFile) {
                    // Undone whole, the record and its audit entries with it.
                    throw new PictureRefused($kept);
                }

                return [$record, $kept];
            });
        } catch (PictureRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Remove a picture of an item: its file, then its record; the pictures after it move up.
     *
     * @param  Item  $item  The item.
     * @param  ItemPicture  $picture  One of its pictures.
     * @return bool Whether it was there to remove.
     */
    public function remove(Item $item, ItemPicture $picture): bool
    {
        return $this->connections->connection()->transaction(function () use ($item, $picture): bool {
            self::lock($item);
            $stored = ItemPicture::query()->whereKey($picture->id)->where('item_id', $item->id)->lockForUpdate()->first();
            if ($stored === null) {
                return false;
            }
            $this->files->removeAllOf(self::PURPOSE, $stored);
            $stored->delete();
            foreach (ItemPicture::query()->where('item_id', $item->id)->where('position', '>', $stored->position)->orderBy('position')->get() as $after) {
                $after->position--;
                $after->save();
            }

            return true;
        });
    }

    /**
     * Put an item's pictures in an order, inside the caller's transaction, which holds the item's row.
     *
     * @param  Item  $item  The item, its row taken for update.
     * @param  list<string>  $pictureIds  Its pictures' ids, in the order to show.
     * @return Refusal|null A refusal with code `invalidArgument` naming `pictureIds` where the list is not exactly
     *                      the item's pictures, each once; nothing changed.
     */
    public function order(Item $item, array $pictureIds): ?Refusal
    {
        $pictures = ItemPicture::query()->where('item_id', $item->id)->get()->keyBy('public_id')->all();
        $given = $pictureIds;
        $held = array_map(strval(...), array_keys($pictures));
        sort($given);
        sort($held);
        if ($given !== $held) {
            return StandardRefusals::invalidArgument(['pictureIds' => 'Give each of the item\'s pictures once, in the order to show, and no other.']);
        }
        foreach ($pictureIds as $position => $pictureId) {
            $picture = $pictures[$pictureId];
            $picture->position = $position;
            if ($picture->isDirty()) {
                $picture->save();
            }
        }

        return null;
    }

    /**
     * The pictures of items, in each item's order, each with its file, read in two queries.
     *
     * @param  list<int>  $itemKeys  The items' row keys.
     * @return array<int, list<array{0: ItemPicture, 1: StoredFile}>> By item row key; an item with none is
     *                                                                left out.
     */
    public function of(array $itemKeys): array
    {
        if ($itemKeys === []) {
            return [];
        }
        $pictures = ItemPicture::query()->whereIn('item_id', $itemKeys)->orderBy('item_id')->orderBy('position')->get();
        $files = $pictures->isEmpty() ? [] : StoredFile::query()->where('purpose', self::PURPOSE)->whereIn('owner_id', $pictures->modelKeys())->get()->keyBy('owner_id')->all();
        $found = [];
        foreach ($pictures as $picture) {
            if (isset($files[$picture->id])) {
                $found[$picture->item_id][] = [$picture, $files[$picture->id]];
            }
        }

        return $found;
    }

    /**
     * A picture of an item by its id, or null where the item has no such picture.
     *
     * @param  Item  $item  The item.
     * @param  string  $publicId  The picture's id.
     */
    public function find(Item $item, string $publicId): ?ItemPicture
    {
        return ItemPicture::query()->where('item_id', $item->id)->where('public_id', $publicId)->first();
    }

    /**
     * A picture as an answer: the file, with the stored files' own headers.
     *
     * @param  ItemPicture  $picture  The picture.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where its file is gone;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(ItemPicture $picture): StoredFileDownload|Refusal
    {
        $files = $this->files->of(self::PURPOSE, $picture);
        if ($files === []) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $picture, $files[0]->public_id, 'picture');
    }

    /**
     * Take an item's row for update, so changes of its pictures take turns.
     *
     * @param  Item  $item  The item.
     */
    private static function lock(Item $item): void
    {
        Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
    }
}
