{{--
    The ways to pay of one paying form (docs/design.md PAY-4, App\Services\Checkout\PaymentChoice): for each set
    the server offers more than one plugin in, "Pay with" and one radio button for each plugin by its name, in
    the order the payment settings give, the first chosen, or the one chosen before where the form comes back
    refused. A set of one plugin, or of none, draws nothing. A form whose box saves the card draws two sets,
    each shown while the box says so (data-mh-shown-when, public/assets/formFits.js, which the page loads);
    with script off both are shown, and the press reads the set of the checkout it starts.
--}}
@props(['choice', 'testid' => 'payWith'])
@use('App\Services\Checkout\PaymentChoice')
@foreach ($choice->shown() as $set)
    @php($field = PaymentChoice::fieldOf($set['key']))
    @php($before = old(PaymentChoice::FIELD.'.'.$set['key']))
    @php($chosen = in_array($before, array_map(static fn (\App\ApiClient\CheckoutsPlugin $plugin): string => $plugin->id, $set['plugins']), true) ? $before : $set['plugins'][0]->id)
    <fieldset class="mb-3" data-testid="{{ $testid }}" @if ($set['shownWhen'] !== null) data-mh-shown-when="{{ $set['shownWhen'] }}" @endif>
        <legend class="form-label">Pay with</legend>
        @foreach ($set['plugins'] as $plugin)
            <label class="form-check">
                <input class="form-check-input" type="radio" name="{{ $field }}" value="{{ $plugin->id }}" @checked($plugin->id === $chosen)>
                <span class="form-check-label">{{ $plugin->name }}</span>
            </label>
        @endforeach
    </fieldset>
@endforeach
