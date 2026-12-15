{{--
    The group Store items of a program's and of a session's page (EVT-45, SVC-13;
    App\Http\Controllers\Admin\Programs\ShowProgram, App\Http\Controllers\Admin\Sessions\ShowSession): the Store
    items the record lists, which go in the same save as its other fields, as a line of pills
    (<x-pills-field>): each item listed a pill with its remove mark, in the record's order, marked where the
    Store does not show it, "None" while there is none, and "+ Add a store item", which searches the Store's
    items by name (admin.picks.storeItems). $rows are the pills, as
    App\Http\Controllers\Admin\Store\ListedItemsChoice::chosenAnswered() gives them, or the list's refusal,
    drawn in the server's words in place of the line, and then nothing of the group is sent. $listed is what
    the record lists as it was read (ListedItemsChoice::listed()), which the form sends back so that the list
    goes only where it changed. $form names the form whose refusal of an item, by its place among those sent,
    stands under the line. $whyOff, the kit's sentence where the person may not read every item, else null,
    draws the line as one the person may not see, with that sentence, and nothing of it is sent.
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
