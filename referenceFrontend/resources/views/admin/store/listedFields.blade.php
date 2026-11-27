{{--
    The group Store items of a course's and of a general event's Edit (EVT-45, SVC-13;
    App\Http\Controllers\Admin\Courses\ShowEditCourse, App\Http\Controllers\Admin\Events\ShowChangeEvent): the
    Store items the record lists, which go in the same save as its other fields. $rows are every item, as
    App\Http\Controllers\Admin\Store\ListedItemsChoice gives them, each with a tick and a field Position, the
    ticked ones first in the order they are listed, numbered 1, 2, …, and the rest by name with no position,
    with "Not shown in the Store" beside one the Store does not show; or the list's refusal, drawn in the
    server's words in place of the ticks, and then nothing of the group is sent. $listed is what the record
    lists as it was read (ListedItemsChoice::listed()), which the form sends back so that the list goes only
    where it changed. $form names the form whose refusal names an item by its place among those sent.
    $whyOff, the kit's sentence where the person may not read every item, else null, draws the group disabled
    with it, and nothing of it is sent. With script
    on, public/assets/orderRows.js hides the positions and draws Move up and Move down on each ticked row.
--}}
@use('App\Http\Controllers\Admin\Store\ListedItemsChoice')
@use('App\Support\Api\ShownRefusal')
@php($chosenAt = 0)
<fieldset class="mb-3" data-testid="listedItemsField" data-mh-order @disabled($whyOff !== null)>
    <legend class="form-label">Store items</legend>
    <p class="form-hint mt-0">Items people can buy to go with it, such as a kit or spare parts. A person opens them from their registration. They are shown in this order, up to {{ ListedItemsChoice::MOST }}.</p>
    @if ($whyOff !== null)
        <p class="form-hint" data-testid="listedItemsNoPermission">{{ $whyOff }}</p>
    @elseif ($rows instanceof ShownRefusal)
        <x-refusal :refusal="$rows" />
    @else
        <input type="hidden" name="{{ ListedItemsChoice::DRAWN }}" value="1">
        <input type="hidden" name="{{ ListedItemsChoice::LISTED }}" value="{{ \App\Support\Admin\RecordTags::keptFromSending(request(), $form) && is_string(old(ListedItemsChoice::LISTED)) ? old(ListedItemsChoice::LISTED) : $listed }}">
        @if ($rows === [])
            <p class="text-secondary mb-0" data-testid="noItemsToChoose">There is no item to choose.</p>
        @else
            @foreach ($rows as $row)
                @php($fault = $row['chosen'] ? $faults->fieldFor($form, ListedItemsChoice::FIELD.'.'.$chosenAt++) : null)
                <div class="mh-order-row" data-testid="itemChoice" data-mh-order-row data-mh-order-title="{{ $row['name'] }}">
                    <label class="form-check mh-order-row__choice">
                        <input @class(['form-check-input', 'is-invalid' => $fault !== null]) type="checkbox" name="{{ ListedItemsChoice::FIELD }}[]" data-mh-order-tick value="{{ $row['id'] }}" @checked($row['chosen'])>
                        <span class="form-check-label">{{ $row['name'] }}@if (! $row['shown']) <span class="text-secondary" data-testid="itemNotShown">· Not shown in the Store</span>@endif</span>
                        @if ($fault !== null)
                            <span class="invalid-feedback d-block">{{ $fault }}</span>
                        @endif
                    </label>
                    <span class="mh-order-row__position" data-mh-order-position>
                        <label class="form-label mb-0" for="itemPosition-{{ $row['id'] }}">Position<span class="visually-hidden"> of {{ $row['name'] }}</span></label>
                        <input class="form-control form-control-sm" type="number" min="1" step="1" inputmode="numeric" id="itemPosition-{{ $row['id'] }}" name="{{ ListedItemsChoice::POSITIONS }}[{{ $row['id'] }}]" value="{{ $row['position'] }}" data-testid="itemPosition">
                    </span>
                </div>
            @endforeach
        @endif
    @endif
</fieldset>
