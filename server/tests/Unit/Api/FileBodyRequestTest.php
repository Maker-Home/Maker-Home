<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\FileBodyRequest;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Tests\Support\Api\Operations\SamplePictureRequest;
use Tests\TestCase;

/**
 * A file sent as an operation's body (docs/design.md SEC-17, SEC-48): the form request holds the body as
 * the stream PHP gives and never a copy of it, reads it no further than one byte past the largest file
 * its purpose takes, and answers a body that arrived shorter than its stated length, which PHP could not
 * hold, as unavailable for now, never as an empty file.
 */
final class FileBodyRequestTest extends TestCase
{
    public function test_the_form_request_holds_the_requests_own_stream_and_no_copy_of_the_body(): void
    {
        $stream = fopen('php://temp', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, 'the bytes of a file');

        $taken = SamplePictureRequest::taken($this->request('PUT', $stream), $this->app);

        $this->assertSame($stream, $taken->getContent(true), 'The body is the stream itself, not a string read from it.');
    }

    public function test_a_body_is_read_no_further_than_one_byte_past_the_largest_file_its_purpose_takes(): void
    {
        $sent = $this->taken('PUT', str_repeat('a', 1000), 1000)->sentFile(100);

        $this->assertInstanceOf(\SplFileObject::class, $sent);
        $this->assertSame(str_repeat('a', 101), self::contents($sent), 'One byte past the limit, which the part that keeps it refuses as too large.');
    }

    public function test_a_body_of_its_stated_length_is_the_file(): void
    {
        $sent = $this->taken('PUT', 'the bytes of a file', 19)->sentFile(100);

        $this->assertInstanceOf(\SplFileObject::class, $sent);
        $this->assertSame('the bytes of a file', self::contents($sent));
    }

    public function test_a_body_that_arrived_shorter_than_its_stated_length_is_unavailable_and_never_an_empty_file(): void
    {
        foreach (['', 'the first bytes'] as $arrived) {
            $sent = $this->taken('PUT', $arrived, 5000)->sentFile(100_000);

            $this->assertInstanceOf(Refusal::class, $sent, 'A full memory folder is not the caller\'s empty file.');
            $this->assertSame(RefusalCode::Unavailable, $sent->code);
            $this->assertStringContainsString(FileBodyRequest::RETRY_SECONDS.' seconds', $sent->message, 'It says how long to wait.');
        }
    }

    public function test_a_post_whose_stated_length_is_past_what_php_reads_of_a_post_is_too_large(): void
    {
        $postLimit = ini_parse_quantity((string) ini_get('post_max_size'));
        $this->assertGreaterThan(0, $postLimit, 'PHP limits a POST body.');

        $sent = $this->taken('POST', '', $postLimit + 1)->sentFile($postLimit * 2);

        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertSame(RefusalCode::RequestTooLarge, $sent->code, 'PHP dropped the body: it was too large, and waiting would not help.');
    }

    /**
     * The form request of a body with a stated length.
     *
     * @param  string  $method  The method.
     * @param  string  $body  What arrived.
     * @param  int  $statedBytes  The length the request states.
     */
    private function taken(string $method, string $body, int $statedBytes): SamplePictureRequest
    {
        return SamplePictureRequest::taken($this->request($method, $body, $statedBytes), $this->app);
    }

    /**
     * A request of an upload.
     *
     * @param  string  $method  The method.
     * @param  string|resource  $body  What arrived.
     * @param  ?int  $statedBytes  The length the request states, if it states one.
     */
    private function request(string $method, mixed $body, ?int $statedBytes = null): Request
    {
        $server = ['CONTENT_TYPE' => 'application/octet-stream', ...($statedBytes === null ? [] : ['HTTP_CONTENT_LENGTH' => (string) $statedBytes])];

        return Request::create('/api/v1/upload', $method, [], [], [], $server, $body);
    }

    /**
     * Everything a file holds, from its start.
     *
     * @param  \SplFileObject  $file  The file.
     */
    private static function contents(\SplFileObject $file): string
    {
        $file->rewind();
        $read = '';
        while (! $file->eof()) {
            $read .= (string) $file->fread(65536);
        }

        return $read;
    }
}
