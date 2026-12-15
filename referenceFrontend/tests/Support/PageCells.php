<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * The cells of a page, each `<td>` and `<dd>` in order, as a person reads them: so that a test asserts
 * on what the cells show and not on the whole page, whose addresses, asset versions and tokens may hold
 * any short text or number by chance. The development bar's table of the page's calls is not the page's
 * own, and its cells are left out.
 */
final class PageCells
{
    /**
     * The text of each cell.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  ?string  $testid  Only the cells marked with this test id; null for every cell.
     * @return list<string>
     */
    public static function of(TestResponse $response, ?string $testid = null): array
    {
        $page = (string) preg_replace('#<section class="mh-devbar.*?</section>#s', '', (string) $response->getContent());
        preg_match_all('#<(td|dd)\b([^>]*)>(.*?)</\1>#s', $page, $cells, PREG_SET_ORDER);
        $texts = [];
        foreach ($cells as $cell) {
            if ($testid === null || str_contains($cell[2], 'data-testid="'.$testid.'"')) {
                $texts[] = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($cell[3]), ENT_QUOTES | ENT_HTML5)));
            }
        }

        return $texts;
    }

    /**
     * Assert that the page draws cells and that none of them holds a text, such as an amount in minor
     * units or a currency's code.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @param  string  $text  The text no cell holds.
     */
    public static function assertNoneHolds(TestResponse $response, string $text): void
    {
        $cells = self::of($response);
        Assert::assertNotSame([], $cells, 'The page draws cells to look in.');
        foreach ($cells as $cell) {
            Assert::assertStringNotContainsString($text, $cell);
        }
    }
}
