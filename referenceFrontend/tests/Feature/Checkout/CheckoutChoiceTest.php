<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\Refusal;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\CheckoutWords;
use App\Services\Checkout\PaymentChoice;
use Illuminate\Http\Request;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The kit's reading of the way to pay a press chose (docs/design.md PAY-4), with the client faked: the
 * check a press that opens something before its checkout makes first ({@see CheckoutStarts::checkChoice()}),
 * and the plugin its checkout is then started through ({@see CheckoutStarts::plugin()}). No plugin the
 * person did not see and choose is ever given: a choice no longer offered is refused, and so is no choice
 * where several are; one offered is given where none was chosen; the check and the start read each use once.
 */
final class CheckoutChoiceTest extends CheckoutTestCase
{
    public function test_a_press_whose_form_drew_no_set_is_not_checked_and_reads_nothing(): void
    {
        $this->assertNull($this->check(['pluginId' => ['pay' => A::id('secondPlugin')]]));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_a_choice_offered_goes_on(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $this->assertNull($this->check(self::chose('singlePayments', A::id('secondPlugin'))));
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
    }

    public function test_a_choice_no_longer_offered_is_refused(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->assertSame(CheckoutWords::NOT_OFFERED, $this->check(self::chose('singlePayments', A::id('secondPlugin')))?->error->message);
    }

    public function test_a_choice_where_none_is_offered_now_is_refused_as_no_way_to_pay(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => []]);

        $this->assertSame(CheckoutWords::NO_WAY_TO_PAY, $this->check(self::chose('singlePayments', A::id('secondPlugin')))?->error->message);
    }

    public function test_no_choice_where_two_are_offered_is_refused(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $this->assertSame(CheckoutWords::NOT_CHOSEN, $this->check(['pluginUse' => ['pay' => 'singlePayments']])?->error->message);
    }

    public function test_no_choice_where_one_or_none_is_offered_goes_on(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => []]);

        $this->assertNull($this->check(['pluginUse' => ['pay' => 'singlePayments']]));
        $this->assertNull($this->check(['pluginUse' => ['pay' => 'singlePayments']]));
    }

    public function test_a_refused_list_is_refused(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 503, A::refusal('unavailable', 'The server cannot answer just now.'));

        $this->assertSame('unavailable', $this->check(self::chose('singlePayments', $this->pluginId))?->error->code);
    }

    public function test_a_choice_of_a_use_this_frontend_does_not_know_is_refused_and_reads_nothing(): void
    {
        $this->assertSame(CheckoutWords::NO_WAY_TO_PAY, $this->check(self::chose('somethingElse', $this->pluginId))?->error->message);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_the_set_named_is_checked_alone(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $both = ['pluginUse' => ['pay' => 'singlePayments', 'save' => 'recurringCharges'], 'pluginId' => ['pay' => A::id('secondPlugin'), 'save' => A::id('gonePlugin')]];

        $this->assertNull($this->check($both, PaymentChoice::PAYS));
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
    }

    public function test_every_set_drawn_is_checked_where_none_is_named(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $refused = $this->check(['pluginUse' => ['pay' => 'singlePayments', 'save' => 'recurringCharges'], 'pluginId' => ['pay' => A::id('secondPlugin'), 'save' => A::id('gonePlugin')]]);

        $this->assertSame(CheckoutWords::NOT_OFFERED, $refused?->error->message);
    }

    public function test_the_start_gives_the_plugin_chosen_from_the_read_the_check_made(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $starts = $this->app->make(CheckoutStarts::class);
        $api = $this->app->make(ApiClient::class);
        $offered = $starts->offered($api);
        $request = self::press(self::chose('singlePayments', A::id('secondPlugin')));

        $this->assertNull($starts->checkChoice($offered, $request));
        $plugin = $starts->plugin($api, $request, PaymentPluginUse::SinglePayments, false, $offered);

        $this->assertInstanceOf(CheckoutsPlugin::class, $plugin);
        $this->assertSame(A::id('secondPlugin'), $plugin->id);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'The use is read once for the press.');
    }

    public function test_the_start_with_no_choice_gives_the_one_offered_and_refuses_where_two_are(): void
    {
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $starts = $this->app->make(CheckoutStarts::class);
        $api = $this->app->make(ApiClient::class);

        $one = $starts->plugin($api, self::press([]), PaymentPluginUse::SinglePayments);
        $two = $starts->plugin($api, self::press([]), PaymentPluginUse::SinglePayments);

        $this->assertInstanceOf(CheckoutsPlugin::class, $one);
        $this->assertSame($this->pluginId, $one->id);
        $this->assertInstanceOf(Refusal::class, $two);
        $this->assertSame(CheckoutWords::NOT_CHOSEN, $two->error->message);
    }

    /**
     * The check of a press, with a fresh read of the plugins offered.
     *
     * @param  array<string, mixed>  $fields  What the press sends.
     * @param  ?string  $key  The set named; null for each set drawn.
     */
    private function check(array $fields, ?string $key = null): ?Refusal
    {
        $starts = $this->app->make(CheckoutStarts::class);

        return $starts->checkChoice($starts->offered($this->app->make(ApiClient::class)), self::press($fields), $key);
    }

    /**
     * A press of a form.
     *
     * @param  array<string, mixed>  $fields  What it sends.
     */
    private static function press(array $fields): Request
    {
        return Request::create('/a-paying-form', 'POST', $fields);
    }

    /**
     * What a form sends for a plugin chosen in the set of a checkout that saves no card.
     *
     * @param  string  $use  The use the set was drawn from.
     * @param  string  $pluginId  The plugin chosen.
     * @return array<string, array<string, string>>
     */
    private static function chose(string $use, string $pluginId): array
    {
        return ['pluginUse' => ['pay' => $use], 'pluginId' => ['pay' => $pluginId]];
    }
}
