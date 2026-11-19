<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\RefererPage;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The one rule by which a press goes back to the page it was made on: the Referer is believed only where
 * it is this frontend's own address at exactly a page the caller allows, and only its query is carried.
 */
final class RefererPageTest extends TestCase
{
    /** The list a caller allows. */
    private const string LIST = 'https://frontend.test/admin/store';

    /** One item's page, which the caller also allows. */
    private const string ITEM = 'https://frontend.test/admin/store/items/OneItemOneItemOneItem1';

    public function test_a_referer_at_an_allowed_page_answers_that_page_with_the_referers_query(): void
    {
        $this->assertSame(self::LIST.'?status=active&cursor=abc', RefererPage::at(self::pressFrom(self::LIST.'?status=active&cursor=abc'), self::LIST));
        $this->assertSame(self::ITEM, RefererPage::at(self::pressFrom(self::ITEM), self::LIST, self::ITEM), 'The page of those allowed whose path it is, with no query where it had none.');
    }

    public function test_a_referer_of_another_host_answers_nothing(): void
    {
        $this->assertNull(RefererPage::at(self::pressFrom('https://elsewhere.test/admin/store?status=active'), self::LIST));
        $this->assertNull(RefererPage::at(self::pressFrom('https://frontend.test.elsewhere.test/admin/store'), self::LIST));
        $this->assertNull(RefererPage::at(self::pressFrom('http://frontend.test/admin/store'), self::LIST), 'Another scheme is another origin.');
        $this->assertNull(RefererPage::path(self::pressFrom('https://elsewhere.test/admin/store')));
    }

    public function test_a_path_that_only_begins_like_an_allowed_one_answers_nothing(): void
    {
        $this->assertNull(RefererPage::at(self::pressFrom(self::LIST.'/items/OneItemOneItemOneItem1'), self::LIST));
        $this->assertNull(RefererPage::at(self::pressFrom(self::LIST.'Elsewhere'), self::LIST));
    }

    public function test_another_records_page_answers_nothing(): void
    {
        $this->assertNull(RefererPage::at(self::pressFrom('https://frontend.test/admin/store/items/OtherItemOtherItemOther'), self::LIST, self::ITEM));
    }

    public function test_no_referer_answers_nothing(): void
    {
        $request = Request::create(self::LIST, 'POST');

        $this->assertNull(RefererPage::at($request, self::LIST));
        $this->assertNull(RefererPage::path($request));
    }

    public function test_the_path_of_a_referer_of_this_frontend_is_read_for_a_caller_that_holds_its_own_set(): void
    {
        $this->assertSame('/admin/store/items/OneItemOneItemOneItem1', RefererPage::path(self::pressFrom(self::ITEM.'?a=b')));
        $this->assertSame('/admin/store', RefererPage::pathOf(self::pressFrom(self::ITEM), self::LIST));
        $this->assertNull(RefererPage::pathOf(self::pressFrom(self::ITEM), '/admin/store'), 'An address given without this frontend\'s origin is not read as one of its own.');
    }

    /**
     * A press sent to this frontend from a page, as the browser names it in the Referer.
     *
     * @param  string  $referer  The Referer.
     */
    private static function pressFrom(string $referer): Request
    {
        return Request::create('https://frontend.test/admin/store/items', 'POST', [], [], [], ['HTTP_REFERER' => $referer]);
    }
}
