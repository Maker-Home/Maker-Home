{{--
    The ways to pay of one paying form (docs/design.md PAY-4, App\Services\Checkout\PaymentChoice): for each set
    the server offers more than one plugin in, its legend ("Pay with" where it carries none) and one radio button for each plugin by its name, in
    the order the payment settings give, the first chosen, or the one chosen before where the form comes back
    refused. A set of one plugin, or of none, draws no choice. A form whose box saves the card draws two sets,
    each shown while the box says so (<x-fits>, by the set's rule and `current`, the value of the choice the
    sets follow as the form is drawn: '1' or '' for the box, or the method chosen), and the press reads the
    set of the checkout it starts. Every set, drawn or
    not, sends back the use it was read for (pluginUse[key]), so a press that opens something before its
    checkout checks the choice against what is offered now before it opens anything.
--}}
@props(['choice', 'testid' => 'payWith', 'current' => null])
@use('App\Services\Checkout\PaymentChoice')
@foreach ($choice->sets as $set)
    <input type="hidden" name="{{ PaymentChoice::useFieldOf($set['key']) }}" value="{{ $set['use'] }}">
@endforeach
@foreach ($choice->shown() as $set)
    @php($field = PaymentChoice::fieldOf($set['key']))
    @php($before = old(PaymentChoice::FIELD.'.'.$set['key']))
    @php($chosen = in_array($before, array_map(static fn (\App\ApiClient\CheckoutsPlugin $plugin): string => $plugin->id, $set['plugins']), true) ? $before : $set['plugins'][0]->id)
    <x-choices class="mb-3" :data-testid="$testid" :shown-when="$set['shownWhen']" :current="$current" :name="$field" :id="PaymentChoice::FIELD.'-'.$set['key']" :label="$set['legend'] ?? PaymentChoice::LEGEND" stacked :hide-label="false" :value="$chosen"
               :choices="collect($set['plugins'])->mapWithKeys(static fn (\App\ApiClient\CheckoutsPlugin $plugin): array => [$plugin->id => $plugin->name])->all()" />
@endforeach
