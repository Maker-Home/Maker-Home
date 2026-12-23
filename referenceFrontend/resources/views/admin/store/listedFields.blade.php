{{--
    The group Store items of a program's and of a session's page (EVT-45, SVC-13): the items the record lists,
    as a line of pills (<x-pills-field>) with a search of the Store's items to add one (admin.picks.storeItems),
    sent in the same save as the record's other fields. $rows are the pills, as
    App\Http\Controllers\Admin\Store\ListedItemsChoice::chosenAnswered() gives them, or the list's refusal,
    drawn in place of the line, when nothing of the group is sent; $listed what the record lists as it was read,
    which the form sends back so the list goes only where it changed; $form the form whose refusal of an item,
    by its place among those sent, stands under the line; $whyOff the kit's sentence where the person may not
    read every item, else null, which draws the line as one they may not see and sends nothing of it.
--}}
@use('App\Http\Controllers\Admin\Store\ListedItemsChoice')
@use('App\Support\Api\ShownRefusal')
<div data-testid="listedItemsField">
    @if ($rows instanceof ShownRefusal)
        <fieldset class="mb-3">
            <legend class="form-label">Store items</legend>
            <x-refusal :refusal="$rows" />
        </fieldset>
    @else
        <x-pills-field :form="$form" :faults="$faults" :field="ListedItemsChoice::FIELD" :name="ListedItemsChoice::FIELD" label="Store items" :chosen="$rows"
                       :search="route('admin.picks.storeItems')" add-label="+ Add a store item" :unseen="$whyOff !== null"
                       :hint="'Items people can buy to go with it, such as a kit or spare parts. A person opens them from their registration. They are shown in this order, up to '.ListedItemsChoice::MOST.'.'" testid="listedItems">
            @if ($whyOff === null)
                <input type="hidden" name="{{ ListedItemsChoice::DRAWN }}" value="1">
                <input type="hidden" name="{{ ListedItemsChoice::LISTED }}" value="{{ \App\Support\Admin\RecordTags::keptFromSending(request(), $form) && is_string(old(ListedItemsChoice::LISTED)) ? old(ListedItemsChoice::LISTED) : $listed }}">
            @endif
        </x-pills-field>
    @endif
</div>
