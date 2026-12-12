<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Http\Middleware\RequireIfMatch;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * The checks of the writes that take their record's tag (docs/design.md API-26), for a test of an area's
 * guarded writes: each write is described once, by the record it is made on, the call, another caller's
 * change of that record meanwhile and what is stored of it, and each check sends it as a client would.
 *
 * A write is an array of four closures: `record` makes a fresh record and gives the path of its read;
 * `write` sends the write on that record with the headers given; `meanwhile` changes the record as another
 * caller would, so a tag read before it is stale; `stored` gives what is stored of the record, compared
 * before and after a refused write. A write whose answer is another record than the one read, such as a given
 * role guarded by its person's tag, says so with `answersOther` set to true. A record with no read of one,
 * whose tag is its row's, gives as `record` the path its writes name it by, and as `row` the path of the list
 * that gives the row, such as `/api/v1/savedViews` for `/api/v1/savedViews/<id>`.
 *
 * A write may instead be described as it is sent ({@see self::assertStaleRefusedAndCurrentTakenAsSent()}): one
 * closure makes a fresh record and gives the call's method, path and body, with `meanwhile` and `stored` of
 * that record, and `send` where the body is not JSON, such as a picture's bytes, and `as` where another caller makes it than the one given. Its tag is found as a client that read the record finds it, from the record's read or from its
 * row in a list, so a record with no read of one is described the same way.
 *
 * @phpstan-type GuardedWrite array{record: Closure(): string, write: Closure(string, array<string, string>): TestResponse<Response>, meanwhile: Closure(string): void, stored: Closure(string): mixed, answersOther?: bool, row?: string}
 * @phpstan-type SentWrite array{method: string, uri: string, body: ?array<string, mixed>, meanwhile: Closure(): void, stored: Closure(): mixed, answersRecord?: bool, send?: Closure(array<string, string>): TestResponse<Response>, as?: array<string, string>}
 *
 * @mixin ApiTestCase
 */
trait GuardedWrites
{
    /**
     * Send each write made from a tag another's change has moved past: refused `changedSinceRead`, with nothing
     * written and no audit entry; and then from the tag the record's read gives now: taken, answering, where it
     * answers the record, the tag the read now gives.
     *
     * @param  array<string, GuardedWrite>  $writes  The writes, by operation.
     * @param  array<string, string>  $as  The headers of a caller who reads and writes each record.
     */
    protected function assertStaleRefusedAndCurrentTaken(array $writes, array $as): void
    {
        foreach ($writes as $name => $write) {
            $read = ($write['record'])();
            $stale = $this->tagged($write, $read, $as);
            $this->assertArrayHasKey(RequireIfMatch::HEADER, $stale, "{$name}: the caller reads the record");
            ($write['meanwhile'])($read);
            $stored = ($write['stored'])($read);
            $entries = DB::table('audit_entries')->count();

            $refused = ($write['write'])($read, $stale);

            $this->assertSame([412, 'changedSinceRead'], [$refused->getStatusCode(), $refused->json('error.code')], $name);
            $this->assertEquals($stored, ($write['stored'])($read), "{$name} changes nothing");
            $this->assertSame($entries, DB::table('audit_entries')->count(), "{$name} writes no audit entry");

            $this->assertTaken($name, $read, ($write['write'])($read, $this->tagged($write, $read, $as)), $as, $write);
        }
    }

    /**
     * Send each write, described as it is sent, from a tag another's change has moved past: refused
     * `changedSinceRead`, with nothing written and no audit entry; and then from the tag a client that read the
     * record now finds: taken, answering, where it answers the record, the tag a client then finds.
     *
     * @param  array<string, Closure(): SentWrite>  $writes  For each operation, what makes a fresh record and describes the write on it.
     * @param  array<string, string>  $given  The headers of a caller who reads and writes each record, but one that names its own.
     */
    protected function assertStaleRefusedAndCurrentTakenAsSent(array $writes, array $given): void
    {
        foreach ($writes as $name => $make) {
            $write = $make();
            $as = $write['as'] ?? $given;
            $stale = $this->withTagOfWritten($write['method'], $write['uri'], $write['body'], $as);
            $this->assertArrayHasKey(RequireIfMatch::HEADER, $stale, "{$name}: the caller is given the record");
            ($write['meanwhile'])();
            $this->assertNotSame($stale, $this->withTagOfWritten($write['method'], $write['uri'], $write['body'], $as), "{$name}: the change meanwhile moves the tag");
            $stored = ($write['stored'])();
            $entries = DB::table('audit_entries')->count();
            $send = $write['send'] ?? fn (array $headers): TestResponse => $this->callOperation($write['method'], $write['uri'], $write['body'], $headers);
            $refused = $send($stale);
            $this->assertSame([412, 'changedSinceRead'], [$refused->getStatusCode(), $refused->json('error.code')], $name);
            $this->assertEquals($stored, ($write['stored'])(), "{$name} changes nothing");
            $this->assertSame($entries, DB::table('audit_entries')->count(), "{$name} writes no audit entry");
            $taken = $send($this->withTagOfWritten($write['method'], $write['uri'], $write['body'], $as));
            $this->assertLessThan(300, $taken->getStatusCode(), "{$name} is taken: ".$taken->getContent());
            if ($write['answersRecord'] ?? true) {
                // A record with no read of one is answered as read, and found as a row: the shape's mark differs, the version not.
                $found = (string) ($this->withTagOfWritten($write['method'], $write['uri'], $write['body'], $as)[RequireIfMatch::HEADER] ?? '');
                $this->assertNotSame('', $found, "{$name}: a client still finds the record");
                $this->assertSame(substr($found, 2), substr((string) $taken->json('etag'), 2), "{$name} answers the record with the version a client now finds");
            }
        }
    }

    /**
     * Send each write with no tag: refused `ifMatchNeeded`, with nothing written.
     *
     * @param  array<string, GuardedWrite>  $writes  The writes, by operation.
     * @param  array<string, string>  $as  The headers of a caller who reads and writes each record.
     */
    protected function assertRefusedWithoutTag(array $writes, array $as): void
    {
        foreach ($writes as $name => $write) {
            $read = ($write['record'])();
            $stored = ($write['stored'])($read);

            $refused = ($write['write'])($read, $as);

            $this->assertSame([428, 'ifMatchNeeded'], [$refused->getStatusCode(), $refused->json('error.code')], $name);
            $this->assertEquals($stored, ($write['stored'])($read), "{$name} changes nothing");
        }
    }

    /**
     * Send one write with a weak tag and with `*`: each refused `invalidArgument`, with nothing written.
     *
     * @param  GuardedWrite  $write  The write.
     * @param  array<string, string>  $as  The headers of a caller who reads and writes the record.
     */
    protected function assertWeakAndAnyRefused(array $write, array $as): void
    {
        $read = ($write['record'])();
        $tag = $this->tagged($write, $read, $as)[RequireIfMatch::HEADER] ?? '';
        $stored = ($write['stored'])($read);
        foreach (['W/'.$tag, '*'] as $sent) {
            $refused = ($write['write'])($read, [...$as, RequireIfMatch::HEADER => $sent]);
            $this->assertSame([400, 'invalidArgument'], [$refused->getStatusCode(), $refused->json('error.code')], $sent);
        }
        $this->assertEquals($stored, ($write['stored'])($read));
    }

    /**
     * Send one write as a caller who may make it and is not given the record: taken with no tag, and taken
     * with a stale one, which is not looked at.
     *
     * @param  GuardedWrite  $write  The write.
     * @param  array<string, string>  $blind  The headers of a caller who may write the record and not read it.
     * @param  array<string, string>  $reader  The headers of a caller who reads it, whose tag goes stale.
     */
    protected function assertTakenWithoutReading(array $write, array $blind, array $reader): void
    {
        $read = ($write['record'])();
        $this->assertArrayNotHasKey(RequireIfMatch::HEADER, $this->tagged($write, $read, $blind), 'The caller is not given the record.');
        $this->assertLessThan(300, ($write['write'])($read, $blind)->getStatusCode(), 'Taken with no tag.');

        $read = ($write['record'])();
        $stale = $this->tagged($write, $read, $reader)[RequireIfMatch::HEADER] ?? '';
        ($write['meanwhile'])($read);
        $this->assertLessThan(300, ($write['write'])($read, [...$blind, RequireIfMatch::HEADER => $stale])->getStatusCode(), 'Taken with a stale tag.');
    }

    /**
     * Send one write as another caller, a personal token or an integration key, exactly as a person's: refused
     * with no tag, refused from a stale one, and taken from the current one.
     *
     * @param  GuardedWrite  $write  The write.
     * @param  array<string, string>  $as  The headers of the caller.
     * @param  string  $name  Who the caller is, for the messages.
     */
    protected function assertGuardedFor(array $write, array $as, string $name): void
    {
        $read = ($write['record'])();
        $this->assertSame(428, ($write['write'])($read, $as)->getStatusCode(), "{$name} without a tag");
        $stale = $this->tagged($write, $read, $as);
        ($write['meanwhile'])($read);
        $this->assertSame(412, ($write['write'])($read, $stale)->getStatusCode(), "{$name} from a stale tag");
        $this->assertTaken($name, $read, ($write['write'])($read, $this->tagged($write, $read, $as)), $as, $write);
    }

    /**
     * The headers of a caller who drew the record now: with the tag its read gives them, or, for a record with
     * no read of one, the tag of its row of the list.
     *
     * @param  GuardedWrite  $write  The write.
     * @param  string  $read  The path of the record's read, or the path its writes name it by.
     * @param  array<string, string>  $as  Who reads it.
     * @return array<string, string>
     */
    private function tagged(array $write, string $read, array $as): array
    {
        return isset($write['row']) ? $this->withRowTagOfEveryPage($write['row'], basename($read), $as) : $this->withTagOf($read, $as);
    }

    /**
     * A write taken: a success, and where it answers a record of the read's shape, the tag the read now gives;
     * for a record with no read of one, the tag of the record its row now carries, made from the shape of a read.
     *
     * @param  string  $name  The write, for the messages.
     * @param  string  $read  The path of the record's read.
     * @param  TestResponse<Response>  $taken  The write's answer.
     * @param  array<string, string>  $as  Who reads it.
     * @param  GuardedWrite  $write  The write.
     */
    private function assertTaken(string $name, string $read, TestResponse $taken, array $as, array $write): void
    {
        $this->assertLessThan(300, $taken->getStatusCode(), "{$name} is taken: ".$taken->getContent());
        if ($taken->getStatusCode() !== 200 || ($write['answersOther'] ?? false)) {
            return;
        }
        if (isset($write['row'])) {
            $row = $this->withRowTagOfEveryPage($write['row'], basename($read), $as)[RequireIfMatch::HEADER] ?? '';
            $this->assertSame(substr($row, 2), substr((string) $taken->json('etag'), 2), "{$name} answers the record with the tag its row now carries");

            return;
        }
        $this->assertSame($this->callOperation('GET', $read, headers: $as)->json('etag'), $taken->json('etag'), "{$name} answers the record with the tag its read now gives");
    }
}
