<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Lists;

use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Where a press goes once its record is gone (docs/design.md ADM-1): the place the record's page was opened
 * from where it is a page of the admin screens of this site, and the fallback given for anything else, so no
 * address a query carries can send the browser to another site or out of the admin screens.
 */
final class OpenedFromTest extends TestCase
{
    /** The fallback each case is given. */
    private const string FALLBACK = '/admin/broadcasts';

    public function test_a_page_of_the_admin_screens_is_where_the_press_goes_with_its_query(): void
    {
        $this->assertSame('/admin/broadcasts?status=draft', OpenedFrom::afterGone(self::press('/admin/broadcasts?status=draft'), self::FALLBACK));
        $this->assertSame('/admin/people/PersonPersonPersonPerson01', OpenedFrom::afterGone(self::press('/admin/people/PersonPersonPersonPerson01'), self::FALLBACK));
    }

    public function test_no_place_or_a_place_not_believed_goes_to_the_fallback(): void
    {
        $untrusted = [
            'another host' => 'https://elsewhere.example/admin/broadcasts',
            'a scheme-relative address' => '//elsewhere.example/admin/x',
            'a dot-dot step' => '/admin/../elsewhere',
            'an encoded dot-dot step' => '/admin/%2e%2e/elsewhere',
            'a dot step' => '/admin/./broadcasts',
            'a path outside the admin screens' => '/portal/home',
            'a backslash' => '/\\elsewhere.example/admin/x',
            'a script' => 'javascript:alert(1)',
            'a line break' => "/admin/x\r\nLocation: https://elsewhere.example/",
            'too long' => '/admin/'.str_repeat('x', ListAddress::LENGTH),
        ];

        foreach ($untrusted as $case => $from) {
            $this->assertSame(self::FALLBACK, OpenedFrom::afterGone(self::press($from), self::FALLBACK), $case);
        }
        $this->assertSame(self::FALLBACK, OpenedFrom::afterGone(Request::create('/admin/broadcasts/x', 'DELETE'), self::FALLBACK), 'No place given.');
    }

    /**
     * A press whose query carries the place its page was opened from.
     *
     * @param  string  $from  The place, as the query carries it.
     */
    private static function press(string $from): Request
    {
        return Request::create('/admin/broadcasts/x?'.http_build_query([ListAddress::FIELD => $from]), 'DELETE');
    }
}
