<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\Secrets\FrameworkKeys;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Pagination\Cursor;
use Tests\TestCase;

/**
 * A cursor leaves sealed, since it holds row keys, and only a cursor this server sealed is read back.
 */
final class CursorPagerTest extends TestCase
{
    public function test_a_sealed_cursor_opens_and_shows_no_row_key(): void
    {
        $pager = $this->app->make(CursorPager::class);

        $sealed = $pager->seal(new Cursor(['id' => 4711]));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $sealed);
        $this->assertStringNotContainsString('4711', base64_decode(strtr($sealed, '-_', '+/')) ?: '');
        $this->assertLessThanOrEqual(512, strlen($sealed));
        $this->assertSame(4711, $pager->open($sealed)?->parameter('id'));
    }

    public function test_a_changed_or_foreign_cursor_is_not_read(): void
    {
        $pager = $this->app->make(CursorPager::class);
        $sealed = $pager->seal(new Cursor(['id' => 1]));
        $changed = substr($sealed, 0, -2).(str_ends_with($sealed, 'AA') ? 'BB' : 'AA');

        $this->assertNull($pager->open($changed));
        $this->assertNull($pager->open((new Cursor(['id' => 1]))->encode()));
        $this->assertNull($pager->open('not a cursor'));
    }

    public function test_a_page_holds_from_one_to_two_hundred_items_and_fifty_by_default(): void
    {
        $this->assertSame(50, (new PageRequest)->limit);
        $this->assertSame(200, (new PageRequest(null, 200))->limit);
        $this->expectException(\InvalidArgumentException::class);
        new PageRequest(null, 201);
    }

    public function test_the_cursor_is_sealed_under_its_own_derived_key(): void
    {
        $this->assertNotSame(
            $this->app->make(Keyring::class)->derivedKey(new KeyPurpose(CursorPager::PURPOSE_NAME, 1)),
            $this->app->make(Keyring::class)->derivedKey(FrameworkKeys::purpose()),
        );
    }
}
