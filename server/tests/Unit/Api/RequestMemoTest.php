<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Http\Middleware\KeepRequestMemo;
use App\Support\Api\RequestMemo;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * What one read of the API keeps of what it read (P6): nothing outside a request that only reads; inside
 * one, each fact read once, several keys read at once with only those not yet kept asked, a key the read
 * leaves out kept as having nothing, a fact the request wrote kept as written; and everything forgotten
 * when a record is written and when the request ends. Only a call with a safe method keeps anything.
 */
final class RequestMemoTest extends TestCase
{
    public function test_nothing_is_kept_outside_a_request_that_only_reads(): void
    {
        $memo = new RequestMemo;
        $reads = 0;
        $read = static function () use (&$reads): int {
            return ++$reads;
        };

        $memo->put('area', 1, 99);

        $this->assertFalse($memo->isOn());
        $this->assertSame([1, 2], [$memo->one('area', 1, $read), $memo->one('area', 1, $read)], 'Every question reads afresh.');
        $this->assertSame([1 => 'a'], $memo->many('many', [1], static fn (array $keys): array => array_fill_keys($keys, 'a')));
    }

    public function test_a_fact_is_read_once_in_a_request_and_afresh_after_a_record_is_written_and_after_the_request(): void
    {
        $memo = new RequestMemo;
        $reads = 0;
        $read = static function () use (&$reads): int {
            return ++$reads;
        };
        $memo->begin();

        $this->assertSame([1, 1], [$memo->one('area', 1, $read), $memo->one('area', 1, $read)]);
        $this->assertSame(2, $memo->one('area', 2, $read), 'Another key is read of its own.');
        $this->assertSame(3, $memo->one('other', 1, $read), 'Another area is read of its own.');
        $memo->put('area', 1, 40);
        $this->assertSame(40, $memo->one('area', 1, $read), 'A fact the request wrote is answered as written.');

        $memo->forget();
        $this->assertTrue($memo->isOn(), 'A record written empties the memo and keeping goes on.');
        $this->assertSame([4, 4], [$memo->one('area', 1, $read), $memo->one('area', 1, $read)]);

        $memo->end();
        $this->assertFalse($memo->isOn());
        $this->assertSame(5, $memo->one('area', 1, $read));
        $memo->begin();
        $this->assertSame(6, $memo->one('area', 1, $read), 'Nothing is kept from one request to the next.');
    }

    public function test_several_keys_ask_only_those_not_kept_and_answer_in_the_order_given(): void
    {
        $memo = new RequestMemo;
        $asked = [];
        $read = static function (array $keys) use (&$asked): array {
            $asked[] = $keys;
            $found = [];
            foreach ($keys as $key) {
                if ($key !== 3) {
                    $found[$key] = 'fact '.$key;
                }
            }

            return $found;
        };
        $memo->begin();

        $this->assertSame([2 => 'fact 2', 1 => 'fact 1'], $memo->many('area', [2, 3, 1], $read));
        $this->assertSame([4 => 'fact 4', 1 => 'fact 1', 2 => 'fact 2'], $memo->many('area', [4, 3, 1, 2], $read), 'A key the read left out is left out again, and not asked again.');
        $this->assertSame([[2, 3, 1], [4]], $asked);
        $this->assertSame([], $memo->many('area', [3], $read));
        $this->assertSame([[2, 3, 1], [4]], $asked);
    }

    public function test_only_a_call_with_a_safe_method_keeps_what_it_reads_and_the_memo_ends_with_it(): void
    {
        $memo = new RequestMemo;
        $step = new KeepRequestMemo($memo);
        $on = [];
        $next = static function () use ($memo, &$on): Response {
            $on[] = $memo->isOn();

            return new Response;
        };

        foreach (['GET', 'HEAD', 'POST', 'PATCH', 'PUT', 'DELETE'] as $method) {
            $step->handle(Request::create('/api/v1/sessions', $method), $next);
            $this->assertFalse($memo->isOn(), 'The memo ends with the call.');
        }

        $this->assertSame([true, true, false, false, false, false], $on);
    }

    public function test_the_memo_ends_when_the_operation_throws(): void
    {
        $memo = new RequestMemo;

        try {
            new KeepRequestMemo($memo)->handle(Request::create('/api/v1/sessions'), static function (): Response {
                throw new \RuntimeException('The operation failed.');
            });
            $this->fail('The failure is passed on.');
        } catch (\RuntimeException) {
            $this->assertFalse($memo->isOn());
        }
    }
}
