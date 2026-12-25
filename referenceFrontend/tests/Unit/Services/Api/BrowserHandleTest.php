<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Api;

use App\Services\Api\BrowserHandle;
use PHPUnit\Framework\TestCase;

/**
 * The browser's handle: the cookie's value sent and written again only when an answer replaces it, a value not of the
 * server's shape not kept, and a forgotten handle not sent with its cookie taken away.
 */
final class BrowserHandleTest extends TestCase
{
    /** A handle as the server gives one. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    /** Another handle as the server gives one. */
    private const string OTHER_HANDLE = 'anotherBrowserHandleOfFortyLettersAnd456';

    public function test_a_browser_with_no_cookie_has_no_handle_and_nothing_to_write(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived(null);

        $this->assertNull($handle->current());
        $this->assertNull($handle->toWrite());
        $this->assertFalse($handle->toForget());
    }

    public function test_the_handle_the_cookie_held_is_sent_and_not_written_again(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived(self::HANDLE);

        $this->assertSame(self::HANDLE, $handle->current());
        $this->assertNull($handle->toWrite());
    }

    public function test_a_cookie_not_of_the_shape_the_server_gives_is_no_handle(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived('tooShort');

        $this->assertNull($handle->current());
    }

    public function test_a_handle_an_answer_gives_replaces_the_one_the_browser_held_and_is_written(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived(self::HANDLE);

        $this->assertTrue($handle->replace(self::OTHER_HANDLE));

        $this->assertSame(self::OTHER_HANDLE, $handle->current());
        $this->assertSame(self::OTHER_HANDLE, $handle->toWrite());
    }

    public function test_an_answer_that_gives_the_same_handle_writes_nothing(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived(self::HANDLE);
        $handle->replace(self::HANDLE);

        $this->assertNull($handle->toWrite());
    }

    public function test_a_value_not_of_the_shape_is_not_kept(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived(self::HANDLE);

        $this->assertFalse($handle->replace(self::HANDLE."\r\nSet-Cookie: x=y"));
        $this->assertFalse($handle->replace(''));

        $this->assertSame(self::HANDLE, $handle->current());
        $this->assertNull($handle->toWrite());
    }

    public function test_a_forgotten_handle_is_not_sent_and_its_cookie_is_taken_away(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived(self::HANDLE);
        $handle->replace(self::OTHER_HANDLE);

        $handle->forget();

        $this->assertNull($handle->current());
        $this->assertNull($handle->toWrite());
        $this->assertTrue($handle->toForget());
    }

    public function test_a_handle_given_after_it_was_forgotten_is_kept_and_written(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived(self::HANDLE);
        $handle->forget();

        $handle->replace(self::OTHER_HANDLE);

        $this->assertSame(self::OTHER_HANDLE, $handle->current());
        $this->assertSame(self::OTHER_HANDLE, $handle->toWrite());
        $this->assertFalse($handle->toForget());
    }

    public function test_forgetting_with_no_cookie_takes_nothing_away(): void
    {
        $handle = new BrowserHandle;
        $handle->arrived(null);

        $handle->forget();

        $this->assertFalse($handle->toForget());
    }
}
