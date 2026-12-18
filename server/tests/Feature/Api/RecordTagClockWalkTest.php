<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Models\SecondFactor\RecoveryCode;
use App\Services\Contract\ContractFiles;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Api\NoFailureLimit;
use App\Support\Api\RecordTag;
use App\Support\Audit\Actor;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Api\ClockWalk\ClockWalkTable;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * A record's version tag leaves out every field worked out at each read (docs/design.md API-26, P6): the
 * walk loads the sample set and reads, as the sample admin, who sees every field, every read of the
 * contract whose path it can fill, collects every record that carries a tag, moves the clock a minute, a
 * day and a year, reads each again, and fails a record whose tag moved, naming its schema and the fields
 * that differ.
 *
 * A path with no parameter is read at once; a parameter is filled with up to three ids, or keys, from the
 * rows of the list at the path before it, so `/people` fills `{personId}`. No read sends `include`.
 *
 * The schemas not checked yet are a table, one file per folder of resources ({@see ClockWalkTable}): the
 * walk skips a schema listed there, and fails a listed schema that now holds still, so the table only
 * shrinks.
 *
 * It takes seconds, so it is in the group slow, which the default run leaves out and a landing runs.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class RecordTagClockWalkTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;

    /** How many ids of a list's rows fill a parameter of the path after it. */
    private const int IDS_PER_PARAMETER = 3;

    /** The moves of the clock, in seconds: a minute, a day and a year. */
    private const array MOVES = ['a minute' => 60, 'a day' => 86_400, 'a year' => 31_536_000];

    /** @var array<string, mixed> The contract, as committed. */
    private array $contract = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5b::1']);
        $this->app->make(StoredSettings::class)->refresh();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        // The walk makes hundreds of reads from one caller, and some are refused it, as a first-party read is.
        foreach (RateLimitClass::cases() as $class) {
            RateLimiter::for($class->value, static fn (): Limit => Limit::none());
        }
        $this->swap(FailureLimit::class, new NoFailureLimit);
        $this->contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
    }

    public function test_no_records_tag_moves_with_the_clock(): void
    {
        $admin = $this->asSystem(fn (): Person => $this->app->make(SampleAdminFixture::class)->sampleAdmin());
        $callers = $this->app->make(CallerFixture::class);
        $token = $this->asSystem(static fn (): array => $callers->admin($admin));
        $notYet = ClockWalkTable::schemas();
        $read = $this->readEverything($token['headers']);
        $this->assertNotEmpty($read, 'The walk read records.');

        $moved = [];
        $heldStill = array_fill_keys(array_keys($notYet), true);
        $first = (string) $token['session']->public_id;
        // The recovery codes of the sign-in before are replaced by the next, so an entry about one names a record that is gone.
        $firstCodes = array_values(array_map(strval(...), (new RecoveryCode)->newQuery()->where('person_id', $admin->id)->pluck('public_id')->all()));
        foreach (self::MOVES as $move => $seconds) {
            $this->travel($seconds)->seconds();
            // The admin signs in again with a second factor just proven, as one would after the clock moved, so
            // their roles' powers are live; a record of the sign-in before is of another credential.
            $token = $this->asSystem(static fn (): array => $callers->admin($admin));
            foreach ($read as $url => $before) {
                $after = $this->records($url, $this->getResponse($url, $token['headers']));
                foreach ($before as $at => [$schema, $record]) {
                    if (! isset($after[$at]) || $after[$at][1]->{RecordTag::FIELD} === $record->{RecordTag::FIELD}
                        || str_contains((string) json_encode($record), $first) || self::mentionsAny($record, $firstCodes)) {
                        continue;
                    }
                    unset($heldStill[$schema]);
                    if (! isset($notYet[$schema])) {
                        $moved[$schema] ??= "{$schema} ({$move}, {$url} at {$at}): ".implode(', ', self::differing($record, $after[$at][1]));
                    }
                }
            }
        }

        $this->assertSame([], array_values($moved), 'A record\'s tag moved with the clock: each field named is worked out at each read and marked Derived, or the schema waits in the table of '.ClockWalkTable::class.".\n".implode("\n", ClockWalkTable::byFolder(array_keys($moved))));
        $this->assertSame([], array_keys(array_intersect_key($heldStill, $this->schemasRead($read))), 'A schema in the table of those not checked yet now holds still: take it out of the table.');
    }

    /**
     * Whether a record's answer holds any of some public ids.
     *
     * @param  object  $record  The record as answered.
     * @param  list<string>  $ids  The public ids.
     */
    private static function mentionsAny(object $record, array $ids): bool
    {
        $text = (string) json_encode($record);
        foreach ($ids as $id) {
            if (str_contains($text, $id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run something as the system acting at a developer's request.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }

    /**
     * Read every read of the contract whose path can be filled, as the caller: each answer's records that
     * carry a tag, by the address read.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, array<string, array{0: string, 1: \stdClass}>> By the address, then where in the answer.
     */
    private function readEverything(array $headers): array
    {
        $read = [];
        $filled = [];
        $paths = array_keys(is_array($this->contract['paths'] ?? null) ? $this->contract['paths'] : []);
        sort($paths);
        foreach ($paths as $template) {
            if (! is_array($this->contract['paths'][$template]['get'] ?? null)) {
                continue;
            }
            foreach ($this->filled($template, $headers, $filled) as $url) {
                $records = $this->records($url, $this->getResponse($url, $headers));
                if ($records !== []) {
                    $read[$url] = $records;
                }
            }
        }

        return $read;
    }

    /**
     * The addresses a path template is read at: itself where it has no parameter, and, for its last
     * parameter, up to three ids or keys from the rows of the list at the path before it, under each
     * address that path's own parameters were filled with.
     *
     * @param  string  $template  The path template.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  array<string, list<string>>  $filled  The addresses each template was filled with so far.
     * @return list<string>
     *
     * @param-out array<string, list<string>> $filled
     */
    private function filled(string $template, array $headers, array &$filled): array
    {
        if (isset($filled[$template])) {
            return $filled[$template];
        }
        if (preg_match('#^(.*)/\{([A-Za-z]+)\}(.*)$#', $template, $parts) !== 1) {
            return $filled[$template] = [$template];
        }
        [, $before, $parameter, $after] = $parts;
        if (str_contains($after, '{')) {
            // Only the last parameter is filled here; one further in comes from its own list.
            return $filled[$template] = [];
        }
        $urls = [];
        foreach ($this->filled($before, $headers, $filled) as $list) {
            $page = $this->getResponse($list, $headers);
            $items = $page instanceof \stdClass && is_array($page->items ?? null) ? array_slice($page->items, 0, self::IDS_PER_PARAMETER) : [];
            foreach ($items as $row) {
                $value = $row instanceof \stdClass ? ($row->{$parameter} ?? (str_ends_with($parameter, 'Id') ? ($row->id ?? null) : ($row->key ?? null))) : null;
                if (is_string($value)) {
                    $urls[] = $list.'/'.rawurlencode($value).$after;
                }
            }
        }

        return $filled[$template] = $urls;
    }

    /**
     * The body of a read at an address, as the caller: null where it is not a JSON object given in full.
     *
     * @param  string  $url  The address.
     * @param  array<string, string>  $headers  The caller's headers.
     */
    private function getResponse(string $url, array $headers): ?\stdClass
    {
        $response = $this->call('GET', $url, [], [], [], $this->transformHeadersToServerVars($headers));
        if ($response->getStatusCode() !== 200 || ! str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')) {
            return null;
        }
        $body = json_decode((string) $response->getContent(), false);

        return $body instanceof \stdClass ? $body : null;
    }

    /**
     * The records an answer holds that carry a tag, each with its schema's name, by where it stands.
     *
     * @param  string  $url  The address it answered.
     * @param  ?\stdClass  $body  The answer.
     * @return array<string, array{0: string, 1: \stdClass}>
     */
    private function records(string $url, ?\stdClass $body): array
    {
        if ($body === null) {
            return [];
        }
        $schema = $this->getResponseSchema($url);
        $found = [];
        $this->walk($body, $schema, '', $found);

        return $found;
    }

    /**
     * Walk a value beside its schema, keeping each record that carries a tag.
     *
     * @param  array<mixed>|\stdClass|scalar|null  $value  The value.
     * @param  ?array<string, mixed>  $schema  Its schema, or null where the contract leaves it open.
     * @param  string  $at  Where it stands.
     * @param  array<string, array{0: string, 1: \stdClass}>  $found  The records found so far.
     * @param  ?string  $name  The name of the schema it was reached through.
     *
     * @param-out array<string, array{0: string, 1: \stdClass}> $found
     */
    private function walk(mixed $value, ?array $schema, string $at, array &$found, ?string $name = null): void
    {
        if ($schema === null) {
            return;
        }
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $reference = substr($schema['$ref'], strlen('#/components/schemas/'));
            $this->walk($value, $this->contract['components']['schemas'][$reference] ?? null, $at, $found, $reference);

            return;
        }
        foreach (is_array($schema['oneOf'] ?? null) ? $schema['oneOf'] : [] as $alternative) {
            if (is_array($alternative) && ($alternative['type'] ?? null) !== 'null') {
                $this->walk($value, $alternative, $at, $found, $name);
            }
        }
        if (is_array($value) && is_array($schema['items'] ?? null)) {
            foreach ($value as $index => $item) {
                $this->walk($item, $schema['items'], "{$at}/{$index}", $found);
            }

            return;
        }
        if (! $value instanceof \stdClass) {
            return;
        }
        if ($name !== null && is_string($value->{RecordTag::FIELD} ?? null)) {
            $named = is_string($value->id ?? null) ? $value->id : (is_string($value->key ?? null) ? $value->key : null);
            // A record named by an id or a key is found again wherever a moved clock puts it in its list.
            $found[$named === null ? $at : "{$name}#{$named}"] = [$name, $value];
        }
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach (get_object_vars($value) as $field => $inner) {
            $fieldSchema = $properties[$field] ?? (is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties'] : null);
            $this->walk($inner, is_array($fieldSchema) ? $fieldSchema : null, "{$at}/{$field}", $found);
        }
    }

    /**
     * The schema of the answer a read gives at an address: the operation whose path names the fewest
     * parameters, where two match.
     *
     * @param  string  $url  The address.
     * @return ?array<string, mixed>
     */
    private function getResponseSchema(string $url): ?array
    {
        $found = null;
        $fewest = PHP_INT_MAX;
        foreach ($this->contract['paths'] as $template => $item) {
            $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote((string) $template, '#')).'$#';
            $parameters = substr_count((string) $template, '{');
            if (is_array($item['get'] ?? null) && preg_match($pattern, $url) === 1 && $parameters < $fewest) {
                $found = $item['get']['responses']['200']['content']['application/json']['schema'] ?? null;
                $fewest = $parameters;
            }
        }

        return is_array($found) ? $found : null;
    }

    /**
     * The names of the schemas of every record read.
     *
     * @param  array<string, array<string, array{0: string, 1: \stdClass}>>  $read  The records, by address.
     * @return array<string, true>
     */
    private function schemasRead(array $read): array
    {
        $names = [];
        foreach ($read as $records) {
            foreach ($records as [$schema]) {
                $names[$schema] = true;
            }
        }

        return $names;
    }

    /**
     * The fields of a record whose value differs between two reads, its tag aside.
     *
     * @param  \stdClass  $before  The first read.
     * @param  \stdClass  $after  The read after the clock moved.
     * @return list<string>
     */
    private static function differing(\stdClass $before, \stdClass $after): array
    {
        $differ = [];
        foreach (array_unique([...array_keys(get_object_vars($before)), ...array_keys(get_object_vars($after))]) as $field) {
            if ($field !== RecordTag::FIELD && json_encode(self::withoutTags($before->{$field} ?? null)) !== json_encode(self::withoutTags($after->{$field} ?? null))) {
                $differ[] = (string) $field;
            }
        }

        return $differ;
    }
}
