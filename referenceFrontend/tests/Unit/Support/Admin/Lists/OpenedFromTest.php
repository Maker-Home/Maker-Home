<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Lists;

use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Where a press goes once its record is gone (docs/design.md ADM-1): the place the record's page was opened
 * from where it is a page of the admin screens of this site, and the fallback given for anything else, so no
 * address a query carries can send the browser to another site or out of the admin screens; and the place,
 * with a search's place beside it, kept from the query or from a form sent again after the dialog.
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

    public function test_the_place_and_a_searchs_place_are_kept_from_the_query_or_else_from_the_form_sent_again_after_the_dialog(): void
    {
        $search = '/admin/search/people?words=ada';
        $query = Request::create('/admin/events/x?'.http_build_query([ListAddress::FIELD => $search, Stepping::AT => '3']), 'PATCH', [ListAddress::FIELD => '/admin/other', Stepping::AT => '9']);
        $sentAgain = Request::create('/admin/events/x', 'PATCH', [ListAddress::FIELD => $search, Stepping::AT => '3']);

        $this->assertSame([ListAddress::FIELD => $search, Stepping::AT => '3'], OpenedFrom::keptOrSent($query), 'The query comes first.');
        $this->assertSame([ListAddress::FIELD => $search, Stepping::AT => '3'], OpenedFrom::keptOrSent($sentAgain), 'The form sent again to the bare address keeps both.');
        $this->assertSame([ListAddress::FIELD => $search], OpenedFrom::keptOrSent(Request::create('/admin/events/x', 'PATCH', [ListAddress::FIELD => $search, Stepping::AT => '0x3'])), 'A place that is no whole number is dropped.');
        $this->assertSame([], OpenedFrom::keptOrSent(Request::create('/admin/events/x', 'PATCH', [Stepping::AT => '3'])), 'A search\'s place alone, with no way back, is nothing.');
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
