<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\QueryText;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * A query's text fields: one given as text is read, one blank, missing or sent twice is nothing, and the filters given
 * are kept by name.
 */
final class QueryTextTest extends TestCase
{
    public function test_a_field_given_as_text_is_read(): void
    {
        $this->assertSame('failed', QueryText::of(Request::create('/x?status=failed'), 'status'));
    }

    public function test_a_field_left_blank_missing_or_sent_twice_is_nothing(): void
    {
        $request = Request::create('/x?blank=&twice[]=a&twice[]=b');

        $this->assertNull(QueryText::of($request, 'blank'));
        $this->assertNull(QueryText::of($request, 'missing'));
        $this->assertNull(QueryText::of($request, 'twice'));
    }

    public function test_the_filters_given_are_kept_by_name_and_the_rest_left_out(): void
    {
        $request = Request::create('/x?job=a&status=&other=b');

        $this->assertSame(['job' => 'a'], QueryText::all($request, ['job', 'status', 'scheduledJobId']));
    }
}
