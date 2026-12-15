<?php

declare(strict_types=1);

namespace Tests\Feature\CalendarFeeds;

use App\Http\Requests\CalendarFeeds\ReadCalendarFeedRequest;
use App\Http\Requests\CalendarFeeds\ReadPersonCalendarFeedRequest;
use App\Models\People\Person;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * The base of the calendar feeds' tests, on the registrations part's base: sessions, registrations and
 * people made through their own parts, real callers and the real permission function, and every setting at
 * its default as a value a test can change.
 */
abstract class CalendarFeedsTestCase extends RegistrationsTestCase
{
    /** The form requests the tag's operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ReadCalendarFeedRequest::class, ReadPersonCalendarFeedRequest::class];

    /**
     * Call an operation, as the base class does, forgetting the tag's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * The sessions of a calendar file, unfolded, each as its properties by name.
     *
     * @param  string  $file  The whole file.
     * @return list<array<string, string>>
     */
    protected static function entriesOf(string $file): array
    {
        $entries = [];
        $current = null;
        foreach (explode("\r\n", str_replace("\r\n ", '', $file)) as $line) {
            if ($line === 'BEGIN:VEVENT') {
                $current = [];
            } elseif ($line === 'END:VEVENT' && $current !== null) {
                $entries[] = $current;
                $current = null;
            } elseif ($current !== null && str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $current[$name] = $value;
            }
        }

        return $entries;
    }

    /**
     * The entries of one session, by their ids: its one entry, under its own id.
     *
     * @param  list<array<string, string>>  $entries  The file's entries.
     * @param  string  $sessionId  The session's id.
     * @return array<string, array<string, string>>
     */
    protected static function entriesOfSession(array $entries, string $sessionId): array
    {
        $found = [];
        foreach ($entries as $entry) {
            if (($entry['UID'] ?? '') === $sessionId) {
                $found[$entry['UID']] = $entry;
            }
        }

        return $found;
    }

    /**
     * Make a person's feed address through the operation, as the person signed in.
     *
     * @param  Person  $person  The person.
     * @return array{address: string, path: string} The whole address, and its path and query as a call sends them.
     */
    protected function urlOf(Person $person): array
    {
        [, $as] = $this->signedIn(person: $person);
        $url = (string) $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/calendarFeed/resetUrl', headers: $as)->assertStatus(201)->json('url');
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);

        return ['address' => $url, 'path' => $path.'?'.$query];
    }
}
