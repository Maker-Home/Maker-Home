<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Services\Admin\AdminFeedback;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * A form's idempotency key is kept after an answer whose outcome is not known and after the key was used with other
 * details, and a new one is drawn after a sure refusal, after another form's unsure answer and on each first view
 * (API-4).
 */
final class IdempotencyKeysTest extends TestCase
{
    /** The key the last sending carried. */
    private const string SENT = 'efefefefefefefefefefefefefefefef';

    /**
     * Each refusal after which a sending's outcome is not known.
     *
     * @return array<string, array{string}>
     */
    public static function unsureCodes(): array
    {
        return ['unavailable' => ['unavailable'], 'unexpected' => ['unexpected'], 'idempotencyKeyInFlight' => ['idempotencyKeyInFlight']];
    }

    #[DataProvider('unsureCodes')]
    public function test_after_an_answer_whose_outcome_is_not_known_the_form_keeps_the_key_it_sent(string $code): void
    {
        $this->assertSame(self::SENT, $this->keys()->forForm($this->after($code, 'assign'), 'assign'));
    }

    #[DataProvider('unsureCodes')]
    public function test_a_pages_one_form_keeps_its_key_after_an_unsure_answer_too(string $code): void
    {
        $this->assertSame(self::SENT, $this->keys()->forForm($this->after($code, null), null));
    }

    public function test_after_the_key_was_used_already_with_other_details_the_form_keeps_the_key_it_sent(): void
    {
        $this->assertSame(self::SENT, $this->keys()->forForm($this->after('idempotencyKeyReused', 'assign'), 'assign'), 'Every further press is answered as the first was.');
        $this->assertSame(self::SENT, $this->keys()->forForm($this->after('idempotencyKeyReused', null), null));
    }

    public function test_after_a_sure_refusal_a_new_key_is_drawn(): void
    {
        $key = $this->keys()->forForm($this->after('unknownReference', 'assign'), 'assign');

        $this->assertNotSame(self::SENT, $key);
        $this->assertSame('000102030405060708090a0b0c0d0e0f', $key);
    }

    public function test_after_another_forms_unsure_answer_a_new_key_is_drawn(): void
    {
        $this->assertNotSame(self::SENT, $this->keys()->forForm($this->after('unexpected', 'other'), 'assign'));
        $this->assertNotSame(self::SENT, $this->keys()->forForm($this->after('unexpected', 'other'), null));
    }

    public function test_a_sent_key_not_of_the_shape_a_page_draws_is_never_put_back(): void
    {
        $this->assertNotSame("bad\nkey", $this->keys()->forForm($this->after('unexpected', 'assign', "bad\nkey"), 'assign'));
    }

    public function test_a_first_view_draws_a_new_key_each_time(): void
    {
        $keys = $this->keys();
        $request = $this->request(new Store('test', new ArraySessionHandler(1)));

        $this->assertNotSame($keys->forForm($request, null), $keys->forForm($request, null));
    }

    /**
     * The keys, from a random source a test can predict.
     */
    private function keys(): IdempotencyKeys
    {
        return new IdempotencyKeys(new FixedRandomSource);
    }

    /**
     * The request for a page drawn after a sending refused with a code.
     *
     * @param  string  $code  The refusal's code.
     * @param  ?string  $form  The form it answered, or null for the page's one.
     * @param  string  $sent  The key the sending carried.
     */
    private function after(string $code, ?string $form, string $sent = self::SENT): Request
    {
        $session = new Store('test', new ArraySessionHandler(1));
        $session->put(AdminFeedback::REFUSAL, [...($form === null ? [] : ['form' => $form]), 'code' => $code, 'message' => 'A refusal.', 'fields' => []]);
        $session->put('_old_input', [IdempotencyKeys::FIELD => $sent]);

        return $this->request($session);
    }

    /**
     * A request for a page with a session.
     *
     * @param  Store  $session  The browser's session.
     */
    private function request(Store $session): Request
    {
        $request = Request::create('/admin/page');
        $request->setLaravelSession($session);

        return $request;
    }
}
