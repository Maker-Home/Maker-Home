{{--
    One line of the invoice raised by hand (admin.money.invoices.raise, drawn by <x-repeater> as a table): its
    type, a fee or a materials fee, its words and its amount before tax, in $currency, each in a cell of its
    own, and Remove ($remove) last. $place is the line's place, or App\Support\Kit\Repeater::PLACE in the
    template of an empty line; what was typed comes back after a refusal or a press of Add or Remove with
    script off, and a fault is drawn under its field in its cell.
--}}
@use('App\ApiClient\RaiseInvoiceRequestLinesType')
@php
    $types = [RaiseInvoiceRequestLinesType::Fee->value => 'Fee', RaiseInvoiceRequestLinesType::MaterialsFee->value => 'Materials fee'];
    $chosen = $faults->form === $form ? old('lines.'.$place.'.type', RaiseInvoiceRequestLinesType::Fee->value) : RaiseInvoiceRequestLinesType::Fee->value;
@endphp
<tr data-testid="raiseLine">
    <td><x-field :field="'lines.'.$place.'.type'" :name="'lines['.$place.'][type]'" :id="'raiseInvoice-lines-'.$place.'-type'" label="Type" type="select" width="medium" :value="$chosen" :options="$types" /></td>
    <td><x-field :form="$form" :faults="$faults" :field="'lines.'.$place.'.words'" :name="'lines['.$place.'][words]'" label="Description" value="" autocomplete="off" /></td>
    <td><x-field :form="$form" :faults="$faults" :field="'lines.'.$place.'.amount'" :name="'lines['.$place.'][amount]'" :label="'Amount before tax, in '.$currency" width="short" value="" autocomplete="off" /></td>
    {{ $remove }}
</tr>
