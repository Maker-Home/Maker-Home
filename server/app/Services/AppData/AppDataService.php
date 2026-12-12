<?php

declare(strict_types=1);

namespace App\Services\AppData;

use App\Http\Requests\AppData\ChangeAppDataRequest;
use App\Models\AppData\AppData;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Settings\MergePatch;
use App\Support\Settings\SettingValues;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What apps keep about people (docs/design.md API-27): the one place their objects are read, changed and
 * removed. An object belongs to one app and one person. The server reads no meaning into it: nothing here
 * looks inside it but to merge a change into it and to measure it, and nothing of it is logged, put in an
 * error or kept in the trail (its column is of the audit class Secret).
 *
 * A change is applied by JSON Merge Patch (RFC 7396), under a lock on the person's row, so two changes sent
 * at once both land, one after the other, and a change for a person merged away while it waited is
 * answered not found. An object left empty is no row at all.
 */
final readonly class AppDataService
{
    /** How the object is written as JSON text: compact, as it is measured. */
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * What an app keeps about a person: the object, or an empty one where nothing is kept.
     *
     * @param  Person  $person  The person.
     * @param  Client  $client  The app.
     */
    public function read(Person $person, Client $client): \stdClass
    {
        $row = AppData::query()->where('person_id', $person->id)->where('client_id', $client->public_id)->first();

        return $row === null ? new \stdClass : self::decoded($row->data);
    }

    /**
     * Change what an app keeps about a person, by a merge patch: each property named is set, a property
     * set to null is removed, a property that is an object changes the one kept the same way inside, and
     * every property not named stays. An object left empty is removed. A patch with no properties changes
     * nothing, and writes nothing.
     *
     * The app's row is read unremoved under a shared lock after the person's, so a change and a removal of
     * the app sent together never both commit unseen by each other: the removal waits for the change and
     * then removes what it kept, or the change finds the app removed. The removal takes the app's row
     * alone before the rows of app data, and the change takes it before its row of app data, so neither
     * waits on the other in a circle.
     *
     * @param  Person  $person  The person.
     * @param  Client  $client  The app.
     * @param  \stdClass  $patch  What to change, as a JSON tree.
     * @return \stdClass|Refusal The object as now kept; a refusal with code `invalidArgument` on `data` where the
     *                           object once changed would be more than {@see ChangeAppDataRequest::MOST_BYTES}
     *                           bytes as compact JSON, or where the patch holds text with a null character,
     *                           which the database cannot keep, or a number too large to write, and nothing
     *                           changed; `notFound` where the person was merged into another while the call
     *                           waited for the lock (MEM-14), or the app was removed.
     */
    public function change(Person $person, Client $client, \stdClass $patch): \stdClass|Refusal
    {
        if (! self::keepable($patch)) {
            return StandardRefusals::invalidArgument(['data' => 'This holds text with a null character or a number too large to keep.']);
        }

        return $this->connections->connection()->transaction(static function () use ($person, $client, $patch): \stdClass|Refusal {
            if (Person::query()->whereKey($person->id)->whereNull('merged_into_person_id')->lockForUpdate()->first() === null) {
                return StandardRefusals::notFound();
            }
            if (Client::query()->whereKey($client->getKey())->where('revoked', false)->sharedLock()->first() === null) {
                return StandardRefusals::notFound();
            }
            $row = AppData::query()->where('person_id', $person->id)->where('client_id', $client->public_id)->lockForUpdate()->first();
            $changed = MergePatch::apply($row === null ? null : self::decoded($row->data), $patch);
            if (get_object_vars($changed) === []) {
                $row?->delete();

                return $changed;
            }
            $text = json_encode($changed, self::JSON_FLAGS);
            if (strlen($text) > ChangeAppDataRequest::MOST_BYTES) {
                return StandardRefusals::invalidArgument(['data' => 'This would make what the app keeps more than '.ChangeAppDataRequest::MOST_BYTES.' bytes of JSON.']);
            }
            if ($row === null || self::canonical(self::decoded($row->data)) !== self::canonical($changed)) {
                $row ??= new AppData(['person_id' => $person->id, 'client_id' => $client->public_id]);
                $row->data = $text;
                $row->save();
            }

            return $changed;
        });
    }

    /**
     * Remove everything an app keeps, each object through the audit path, inside the caller's transaction:
     * what removing the app does (API-27).
     *
     * @param  Client  $client  The app removed.
     */
    public function removeAllOf(Client $client): void
    {
        foreach (AppData::query()->where('client_id', $client->public_id)->orderBy('id')->lockForUpdate()->get() as $row) {
            $row->delete();
        }
    }

    /**
     * Move what apps keep about one person to another, inside a merge's transaction (MEM-14): for each app
     * the kept person's object stays, and the merged person's moves only where the kept person has none,
     * and is removed otherwise.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function moveForMerge(Person $from, Person $to): void
    {
        $kept = array_map(strval(...), AppData::query()->where('person_id', $to->id)->pluck('client_id')->all());
        foreach (AppData::query()->where('person_id', $from->id)->orderBy('id')->get() as $row) {
            if (in_array($row->client_id, $kept, true)) {
                $row->delete();

                continue;
            }
            $row->person_id = $to->id;
            $row->save();
        }
    }

    /**
     * A JSON tree as text whose objects' properties are in one order, so two trees that hold the same are
     * the same text, whatever order the database keeps the properties in.
     *
     * @param  scalar|array<array-key, mixed>|\stdClass|null  $tree  The tree.
     */
    private static function canonical(mixed $tree): string
    {
        $sorted = static function (mixed $value) use (&$sorted): mixed {
            if ($value instanceof \stdClass) {
                $properties = get_object_vars($value);
                ksort($properties, SORT_STRING);

                return (object) array_map($sorted, $properties);
            }

            return is_array($value) ? array_map($sorted, $value) : $value;
        };

        return json_encode($sorted($tree), self::JSON_FLAGS);
    }

    /**
     * Whether the database can keep every value of a JSON tree, and JSON can write it: no text, as a value
     * or a property's name, holds a null character, and every number is finite.
     *
     * @param  scalar|array<array-key, mixed>|\stdClass|null  $tree  The tree.
     */
    private static function keepable(mixed $tree): bool
    {
        if (is_float($tree)) {
            return is_finite($tree);
        }
        if (is_string($tree)) {
            return ! str_contains($tree, "\0");
        }
        if ($tree instanceof \stdClass || is_array($tree)) {
            foreach ((array) $tree as $name => $value) {
                if (! self::keepable((string) $name) || ! self::keepable($value)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The object of a row, as a JSON tree.
     *
     * @param  string  $text  The row's JSON text, which only this service writes, an object.
     *
     * @throws \UnexpectedValueException When the row holds something other than an object.
     */
    private static function decoded(string $text): \stdClass
    {
        $tree = SettingValues::tree($text);
        if (! $tree instanceof \stdClass) {
            throw new \UnexpectedValueException('A row of app data holds something other than an object.');
        }

        return $tree;
    }
}
