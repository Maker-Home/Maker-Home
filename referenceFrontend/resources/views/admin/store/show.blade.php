{{--
    One item of the Store, a page that is its form (App\Http\Controllers\Admin\Store\ShowItem, SVC-1, SVC-3,
    SVC-4, SVC-6, SVC-11, SVC-12, SVC-13, POR-20, PAY-18, ADM-1, D317), and the new item's page ($item null),
    drawn by this one view.

    Under its head (<x-record-head>, the part #itemHead), which stays in view: the way back and stepping
    ($steps), the item's name with its type, its prices and its status beside it, and Save, which sends the
    form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person may not change
    the item. The item has no act of its own, so its head has no More but Discard on a narrow screen. The head
    links to the sections drawn. The page renews (`renews`): the presses of the cards after the form redraw
    their own cards, and the open form takes the item's new tag where what it holds is as drawn, so what is
    typed stays; every value Save writes is carried by a field of the form's sections, drawn from the item as
    it stands.

    Everything under the head is the part #itemBody, which Save and Discard redraw
    (App\Http\Controllers\Admin\Store\ShowItem::WHOLE). The form (#itemForm, PATCH to admin.store.change,
    acting in place) carries $etag, the item's version tag as the page read it or as it was sent where it comes
    back refused, where the page was opened from (so its Save sent again after the dialog that confirms it is
    you, which comes to the bare address, still leads back there), the form's refusal, $othersSaved, the line that a later call of the save was refused after an
    earlier one saved, and, in hidden fields, the item's own fields ($drawnItem) and its tax class
    ($drawnTaxClass) as drawn, so that the save sends only what differs
    (App\Http\Controllers\Admin\Store\ChangeItem). Its sections:
    - Details: the name, the description, whether it is a donation, who can buy it, whether it has numbered
      units, the grace in days, whether it is offered in the Store and whether the Store shows it (SVC-13),
      each choice with a line that says what it does (App\Support\Admin\StoreWords).
    - Prices: one row for each price the item offers, or one empty row for a new one, each a term, an amount
      and Any amount, with Remove, and "+ Add price" under them (<x-repeater>, admin.store.priceRow); then the
      tax class with who advised it, drawn only while at least one class of the table is taxed ($classes; an
      empty list where the person may not read them, or $classesRefusal where they could not be read), and
      disabled, with the kit's sentence, where the person may not set it ($mayTax); then the plans, roles and
      certifications that include its numbered units without charge (admin.store.includedUnits, $included).
    Each field is named as App\Http\Controllers\Admin\Store\ItemInput reads it. A field that does not fit
    the item is drawn disabled, never hidden, with a few words that say why, and is not sent: of an item, whether
    it is a donation and whether it has numbered units, which are set when it is made; of a donation, its
    numbered units and its tax class; of an item that is no donation, Any amount; of an item with numbered units,
    One time; and of one without, Included with. On a new item the choices of donation and of numbered units
    decide it as they are made, by formFits.js (data-mh-enabled-when), which this page loads; with script off
    every field is enabled and the server judges. Every field is drawn disabled with the kit's sentence where
    $fieldsOpen is false. After a refusal, or a press of Add or Remove with script off, the form is drawn with
    what was typed.

    After the form, the cards of other records, each in its section: Pictures, the item's pictures small, in
    order, each with Make first (but the first), which carries the item's version tag as it was read
    (App\Support\Admin\RecordTags), and Remove behind its "are you sure", and Add picture in the card's head,
    which opens the file chooser at once and sends the picture chosen, with $pictureKey, as soon as it is
    chosen (<x-choose-file>, public/assets/chooseFile.js and public/assets/camera.js, which this page loads),
    and with script off opens the form that adds one; Make first, Remove and Add picture redraw the pictures
    (itemPictures), the new one in view and nothing said, with the refusal of any of them inside the card.
    None of them is a field of the form, so the head says nothing of them. Units ($units, a page of its units, a refusal, or null where the card is
    not drawn), with $cursor the page's cursor (ShowItem::UNITS_CURSOR): each row names the unit's number,
    which leads to the unit's page carrying the list's address ($unitsFrom), where it is, whether it is free,
    held or retired, where it stands today in its state's words and tone (SVC-14), the day it is to be cleared
    by where it is to be cleared, and who holds a held one ($holders, by the unit's id), a link to the recurring item; Add a
    unit stands in the card's head and opens its form in a modal, whose save redraws the units (itemUnits);
    under the rows, what plans, roles and certifications include its units, or that none does
    (IncludedWords::itemLine). Recurring ($recurring, a page of the item's recurring items under the list's
    filters, a refusal, or null where the person may not list them), drawn under the list's bar ($bar,
    <x-list-bar>), with a refusal of a saved view's form above the bar; Apply, a view, Clear all and the list's
    pages redraw the bar and the rows in place ($recurringKept is the item and the list's filters,
    $recurringCursor the list's page); each row names the person, which opens the recurring item carrying the
    list's address ($recurringFrom), the unit, the amount, the term, the status and the paid-through day.
    Waitlist ($waitlist, the entries waiting or offered, a refusal, or null where the item has no waitlist).
    Each press is drawn disabled, with the kit's sentence, for a person who may not make the call it makes. On
    a phone each table is a stack of blocks. Every address of the page that comes back to it keeps the list it
    was opened from ($fromList).

    The new item's page has the head with Back alone to the Store, Create where Save stands, and no More and no
    Discard, and Details and Prices alone; its form is sent as a page (data-mh-page) to admin.store.add with
    $idempotencyKey, and Create can be pressed from the start. Create leads to the new item's page.
--}}
@use('App\ApiClient\ItemPriceTerm')
@use('App\ApiClient\ItemTakenBy')
@use('App\Enums\PictureField')
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\Store\AddItemPicture')
@use('App\Http\Controllers\Admin\Store\ChangeItem')
@use('App\Http\Controllers\Admin\Store\ItemInput')
@use('App\Http\Controllers\Admin\Store\SaveItem')
@use('App\Http\Controllers\Admin\Store\ShowItem')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\IncludedWords')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\StoreWords')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
@php
    $form = SaveItem::FORM;
    $new = $item === null;
    $title = $new ? 'New item' : $item->name;
    $typed = $faults->form === $form;
    $refused = $faults->refusalFor($form);
    $whyOff = $fieldsOpen ? null : NoPermission::WORDS;
    $rows = [];
    if ($typed) {
        foreach ((array) old(ItemInput::PRICES, []) as $place => $typedRow) {
            $typedRow = is_array($typedRow) ? $typedRow : [];
            $rows[(int) $place] = [
                'term' => is_string($typedRow[ItemInput::TERM] ?? null) ? $typedRow[ItemInput::TERM] : '',
                'amount' => is_string($typedRow[ItemInput::AMOUNT] ?? null) ? $typedRow[ItemInput::AMOUNT] : '',
                'any' => ($typedRow[ItemInput::ANY_AMOUNT] ?? null) === '1',
            ];
        }
    } else {
        foreach ($item?->prices ?? [] as $price) {
            if ($price->offered) {
                $rows[] = ['term' => $price->term instanceof \BackedEnum ? $price->term->value : $price->term,
                    'amount' => $price->price === null ? '' : MoneyAmount::typed($price->price->amount, $price->price->currency), 'any' => $price->price === null];
            }
        }
    }
    $pricesFault = $faults->fieldFor($form, ItemInput::PRICES);
    $takenBy = $item === null ? ItemTakenBy::MembersInGoodStanding->value : ($item->takenBy instanceof \BackedEnum ? $item->takenBy->value : $item->takenBy);
    $takenBy = $typed ? old('takenBy', $takenBy) : $takenBy;
    $donation = $item?->donation ?? ($typed && old('donation') === '1');
    $numbered = $typed && old('numbered') === '1';
    $graceDays = $item === null ? '0' : (string) intdiv($item->gracePeriodSeconds, ItemInput::DAY);
    $clearDays = $item === null ? '30' : (string) $item->clearDays;
    $setWhenMade = $form.'-setWhenMade';
    $chosenDonation = $item?->donation ?? $donation;
    $chosenNumbered = $item?->numbered ?? $numbered;
    $terms = ItemPriceTerm::cases();
    $yesNo = ['0' => 'No', '1' => 'Yes'];
    if (! $new) {
        $sections = ['itemDetailsSection' => 'Details', 'itemPricesSection' => 'Prices', 'itemPicturesSection' => 'Pictures']
            + ($units !== null ? ['itemUnitsSection' => 'Units'] : [])
            + ($recurring !== null ? ['itemRecurringSection' => 'Recurring'] : [])
            + ($waitlist !== null ? ['itemWaitlistSection' => 'Waitlist'] : []);
        $tone = $item->offered ? Tone::Success : Tone::Neutral;
    }
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        @unless ($new)
            <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
            <script src="/assets/chooseFile.js?v={{ (int) filemtime(public_path('assets/chooseFile.js')) }}" defer></script>
        @endunless
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($new)
        <x-record-head :title="$title" :steps="$steps" :form="ShowItem::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="itemHead" :changed="$typed" :sections="['itemDetailsSection' => 'Details', 'itemPricesSection' => 'Prices']" />
    @else
        <x-record-head :title="$title" :steps="$steps" part="itemHead" :tone="$tone" :form="ShowItem::FORM_ID" :save-why-off="$saveWhyOff" :sections="$sections"
                       :discard="route('admin.store.show', ['itemId' => $item->id, ...$fromList])" :redraw="ShowItem::WHOLE" :changed="$typed" renews>
            <x-slot:line>
                <span data-testid="itemSummary">{{ StoreWords::type($item) }} · {{ StoreWords::prices($item->prices) }} · {{ StoreWords::status($item) }}</span>
            </x-slot:line>
        </x-record-head>
    @endif
    <div class="mh-record" id="itemBody" data-mh-part>
        <form id="{{ ShowItem::FORM_ID }}" class="mh-record__form" method="post" data-testid="itemForm"
              @if ($new) action="{{ route('admin.store.add') }}" data-mh-page @else action="{{ route('admin.store.change', ['itemId' => $item->id, ...$fromList]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Store\ShowItem::WHOLE }}" @endif>
            @csrf
            @if ($new)
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @else
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @isset($fromList[\App\Support\Admin\Lists\ListAddress::FIELD])
                    <input type="hidden" name="{{ \App\Support\Admin\Lists\ListAddress::FIELD }}" value="{{ $fromList[\App\Support\Admin\Lists\ListAddress::FIELD] }}">
                @endisset
            @endif
            @if ($refused !== null)
                <div class="mh-record__refusal" data-testid="itemRefused"><x-refusal :refusal="$refused" /></div>
            @endif
            @if ($othersSaved)
                <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
            @endif
            <x-record-section id="itemDetailsSection" title="Details" card testid="sectionDetails">
                @if ($drawnItem !== null)
                    <input type="hidden" name="{{ ChangeItem::DRAWN_ITEM }}" value="{{ $drawnItem }}">
                @endif
                <fieldset class="mb-0" @disabled(! $fieldsOpen) data-testid="itemFacts">
                    @if ($whyOff !== null)
                        <div class="form-hint mb-2" data-testid="itemFieldsNoPermission">{{ $whyOff }}</div>
                    @endif
                    <x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$item?->name" required autocomplete="off" />
                    <x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$item?->description" />
                    <div class="mb-3" data-testid="donationField">
                        <x-choices name="donation" :id="$form.'-donation'" label="This is a donation" :choices="$yesNo" :value="$chosenDonation ? '1' : '0'" :disabled="$item !== null"
                                   :hint="StoreWords::DONATION_HINT" :form="$form" field="donation" :faults="$faults" :aria-describedby="$item === null ? null : $setWhenMade.'-donation'" />
                        @if ($item !== null)
                            <div class="form-hint" id="{{ $setWhenMade }}-donation" data-testid="donationSetWhenMade">{{ StoreWords::SET_WHEN_MADE }}</div>
                        @endif
                    </div>
                    <x-choices class="mb-3" name="takenBy" :id="$form.'-takenBy'" label="Who can buy it" required stacked :hide-label="false" :value="$takenBy" :form="$form" field="takenBy" :faults="$faults"
                               :choices="collect(ItemTakenBy::cases())->mapWithKeys(static fn (ItemTakenBy $case): array => [$case->value => StoreWords::buyerChoice($case)])->all()" />
                    <fieldset class="mb-3" @if ($item === null) data-mh-enabled-when="donation:0" @endif data-testid="numberedField" @disabled($item !== null)>
                        <x-choices name="numbered" :id="$form.'-numbered'" label="Numbered units" :choices="$yesNo" :value="$chosenNumbered ? '1' : '0'"
                                   :hint="StoreWords::NUMBERED_HINT" :form="$form" field="numbered" :faults="$faults" :aria-describedby="$item === null ? $form.'-numberedDonation' : $setWhenMade.'-numbered'" />
                        @if ($item === null)
                            <div class="form-hint" id="{{ $form }}-numberedDonation" data-mh-disabled-words hidden data-testid="numberedDonation">{{ StoreWords::NO_UNITS_FOR_DONATION }}</div>
                        @else
                            <div class="form-hint" id="{{ $setWhenMade }}-numbered" data-testid="numberedSetWhenMade">{{ StoreWords::SET_WHEN_MADE }}</div>
                        @endif
                    </fieldset>
                    <x-field :form="$form" :faults="$faults" field="gracePeriodDays" label="Grace period, in days" type="number" width="short" :value="$graceDays" required :hint="StoreWords::GRACE_HINT" api-field="gracePeriodSeconds" />
                    <x-field :form="$form" :faults="$faults" field="clearDays" label="Days to clear a unit" type="number" width="short" :value="$clearDays" required :hint="StoreWords::CLEAR_DAYS_HINT" api-field="clearDays" />
                    <div class="mb-3">
                        <x-field :form="$form" :faults="$faults" field="offered" label="Offered in the Store" type="checkbox" :checked="$item?->offered ?? true" :hint="StoreWords::OFFERED_HINT" />
                    </div>
                    <div class="mb-3" data-testid="shownInStoreField">
                        <x-field :form="$form" :faults="$faults" :field="ItemInput::SHOWN_IN_STORE" label="Shown in the Store" type="checkbox" :checked="$item?->shownInStore ?? true" :hint="StoreWords::SHOWN_IN_STORE_HINT" />
                    </div>
        
                </fieldset>
            </x-record-section>
            <x-record-section id="itemPricesSection" title="Prices" card testid="sectionPrices">
                <fieldset class="mb-0" @disabled(! $fieldsOpen) data-testid="itemPrices">
                    @if ($whyOff !== null)
                        <div class="form-hint mb-2">{{ $whyOff }}</div>
                    @endif
                    <fieldset class="mb-3" data-testid="pricesField">
                        <legend class="visually-hidden">Prices</legend>
                        @if ($pricesFault !== null)
                            <div class="invalid-feedback d-block mb-2" id="{{ $form }}-prices-error">{{ $pricesFault }}</div>
                        @endif
                        <x-repeater :name="ItemInput::PRICES" thing="price" :rows="$rows" :blank="['term' => '', 'amount' => '', 'any' => false]" row="admin.store.priceRow" testid="priceRow"
                                    :with="['form' => $form, 'faults' => $faults, 'terms' => $terms, 'item' => $item, 'pricesFault' => $pricesFault]" />
                    </fieldset>
                    @if ($item === null || $item->numbered)
                        @include('admin.store.includedUnits')
                        @if (! $new && IncludedWords::itemLine($item) !== null)
                            <p class="form-hint mb-3" data-testid="itemIncluded">{{ IncludedWords::itemLine($item) }}</p>
                        @endif
                    @else
                        <fieldset class="mb-3" data-testid="includedField" disabled aria-describedby="{{ $form }}-includedNumbered">
                            <legend class="form-label">Included with</legend>
                            <div class="form-hint" id="{{ $form }}-includedNumbered" data-testid="includedNumberedOnly">{{ StoreWords::INCLUDED_NUMBERED_ONLY }}</div>
                        </fieldset>
                    @endif
        
                    @if ($classesRefusal !== null)
                        <x-refusal :refusal="$classesRefusal" />
                    @elseif ($classes !== null)
                        <fieldset @if ($item === null) data-mh-enabled-when="donation:0" @endif @disabled($item?->donation === true) data-testid="taxClassField">
                            @if ($drawnTaxClass !== null)
                                <input type="hidden" name="{{ ChangeItem::DRAWN_TAX_CLASS }}" value="{{ $drawnTaxClass }}">
                            @endif
                            <x-field :form="$form" :faults="$faults" :field="SaveItem::TAX_CLASS" label="Tax class" type="select" :value="$item?->taxClassKey ?? ''" testid="taxClass" :no-permission="! $mayTax"
                                     :options="($classes !== [] || ($item?->taxClassKey ?? '') === '' ? ['' => 'Default'] : []) + collect($classes)->mapWithKeys(static fn ($class): array => [$class->key => $class->name.($class->taxed ? '' : ' (not taxed)')])->all()" />
                            <x-field :form="$form" :faults="$faults" :field="SaveItem::ADVISED_BY" :name="SaveItem::ADVISED_BY" label="Who advised this tax class" width="long" value="" autocomplete="off" :no-permission="! $mayTax" />
                            @if ($item === null || $item->donation)
                                <div class="form-hint mb-3" data-mh-disabled-words @if ($item === null) hidden @endif data-testid="taxClassDonation">{{ StoreWords::DONATION_TAX }}</div>
                            @endif
                        </fieldset>
                    @endif
                </fieldset>
            </x-record-section>
        </form>
        @unless ($new)
            <x-record-section id="itemPicturesSection" title="Pictures" testid="sectionPictures">
            <x-card title="In the order shown" id="picturesTitle" part="itemPictures" testid="pictures" :level="3">
                <x-slot:actions>
                    <x-button small :href="route('admin.store.pictures.new', ['itemId' => $item->id])" modal target="itemPictures" operation="addItemPicture" testid="addPicture" data-mh-choose-file="itemPictureFile">Add picture</x-button>
                    <x-choose-file id="itemPictureFile" :action="route('admin.store.pictures.add', ['itemId' => $item->id, AddItemPicture::FROM_CARD => '1'])" :field="AddItemPicture::FILE_FIELD" :key="$pictureKey" :picture="PictureField::ItemPicture" accept="image/jpeg,image/png,image/webp" />
                </x-slot:actions>
                @if ($faults->refusalFor(AddItemPicture::FORM) !== null)
                    <x-refusal :refusal="$faults->refusalFor(AddItemPicture::FORM)" />
                @endif
                @if ($item->pictures === [])
                    <p class="text-secondary" data-testid="noPictures">No pictures yet.</p>
                @else
                    <ol class="mh-item-pictures__list" aria-label="Pictures in order">
                        @foreach ($item->pictures as $picture)
                            <li class="mh-item-pictures__entry" data-testid="pictureEntry">
                                <img class="mh-item-pictures__small" src="{{ route('store.picture', ['itemId' => $item->id, 'itemPictureId' => $picture->id]) }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="Picture {{ $loop->iteration }}">
                                <div class="d-flex flex-wrap gap-2">
                                    @unless ($loop->first)
                                        <x-permitted-action operation="changeItem" label="Make first" testid="makeFirst" small>
                                            <form method="post" action="{{ route('admin.store.pictures.first', ['itemId' => $item->id, 'itemPictureId' => $picture->id]) }}" data-testid="makeFirst" data-mh-target="itemPictures">
                                                @csrf
                                                @method('PUT')
                                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Store\AddItemPicture::FORM, $item->etag)" />
                                                <x-button small :of="'picture '.($loop->iteration)">Make first</x-button>
                                            </form>
                                        </x-permitted-action>
                                    @endunless
                                    <x-permitted-action operation="removeItemPicture" label="Remove" testid="removePicture" small>
                                        <x-confirm-action :id="'removePicture'.$loop->iteration" testid="removePicture" label="Remove" small :title="'Remove picture '.$loop->iteration.'?'" confirm="Remove" method="delete"
                                                          :action="route('admin.store.pictures.remove', ['itemId' => $item->id, 'itemPictureId' => $picture->id])" :level="3" target="itemPictures">
                                            <p class="mb-0">It is no longer shown in the Store.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-card>
            </x-record-section>
            @if ($units !== null)
            <x-record-section id="itemUnitsSection" title="Units" testid="sectionUnits">
            <div id="itemUnits" data-mh-part>
                    <x-card title="Every unit" id="unitsTitle" part="unitsList" flush testid="units" :level="3">
                        <x-slot:actions>
                            <x-button small :href="route('admin.store.units.new', ['itemId' => $item->id])" modal target="itemUnits" testid="addUnit" operation="addItemUnit">Add a unit</x-button>
                        </x-slot:actions>
                        @if ($units instanceof ShownRefusal)
                            <div class="card-body"><x-refusal :refusal="$units" /></div>
                        @elseif ($units->items === [])
                            <x-empty testid="noUnits">No units yet.</x-empty>
                        @else
                            <x-table label="Units" :headings="['Number', 'Location', 'Status', 'To be cleared by', 'Assigned to']">
                                @foreach ($units->items as $unit)
                                    @php($holder = $holders[$unit->id] ?? null)
                                    <tr data-testid="unitRow">
                                        <td><a href="{{ route('admin.store.unit', ['itemUnitId' => $unit->id, ...$unitsFrom]) }}" data-testid="unitNumber">{{ $unit->number }}</a></td>
                                        <td>{{ $unit->location }}</td>
                                        <td><x-status :tone="ItemWords::unitStateTone($unit)" data-testid="unitStatus">{{ ItemWords::unitState($unit) }}</x-status></td>
                                        <td data-testid="unitClearBy">{{ $unit->clearBy !== null ? MembershipWords::day($unit->clearBy) : '—' }}</td>
                                        <td>
                                            @if ($holder !== null)
                                                <a href="{{ route('admin.store.recurring', ['recurringItemId' => $holder->id]) }}" data-testid="unitHolder">{{ $holder->holder->name }}</a>
                                                <div class="text-secondary small">{{ ItemWords::state($holder->state) }}</div>
                                            @else
                                                —
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </x-table>
                        @endif
                        @if (! $units instanceof ShownRefusal)
                            <x-admin.pager :list="$units" target="unitsList" footer :first="$cursor !== null ? route('admin.store.show', ['itemId' => $item->id, ...$recurringKept, ...$fromList]) : null" :previous="$units->previousCursor !== null ? route('admin.store.show', ['itemId' => $item->id, ...$recurringKept, ...$fromList, ShowItem::UNITS_CURSOR => $units->previousCursor]) : null" :next="$units->nextCursor !== null ? route('admin.store.show', ['itemId' => $item->id, ...$recurringKept, ...$fromList, ShowItem::UNITS_CURSOR => $units->nextCursor]) : null" label="Pages of the units" />
                        @endif
                    </x-card>
            </div>
            </x-record-section>
            @endif
            @if ($recurring !== null)
            <x-record-section id="itemRecurringSection" title="Recurring" testid="sectionRecurring">
                <section class="card" aria-labelledby="recurringTitle" data-testid="recurring">
                    <div class="card-header">
                        <h3 class="card-title" id="recurringTitle">Who holds it</h3>
                    </div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
                        <x-list-bar :bar="$bar" label="Recurring" />
                    </div>
                    <x-list-bar.results>
                        @if ($recurring instanceof ShownRefusal)
                            <div class="card-body"><x-refusal :refusal="$recurring" /></div>
                        @elseif ($recurring->items === [] && $recurringKept === ['itemId' => $item->id])
                            <x-empty testid="noRecurring">Nothing recurring yet.</x-empty>
                        @elseif ($recurring->items === [])
                            <x-empty testid="noRecurringMatch">No recurring item matches these filters.</x-empty>
                        @else
                            <x-table label="Recurring" :headings="['Person', 'Unit', 'Amount', 'Term', 'Status', 'Paid through']">
                                @foreach ($recurring->items as $one)
                                    <tr data-testid="recurringRow">
                                        <td><a href="{{ route('admin.store.recurring', ['recurringItemId' => $one->id, ...$recurringFrom]) }}" data-testid="openRecurring">{{ $one->holder->name }}</a></td>
                                        <td>{{ $one->unit !== null ? ItemWords::unit($one->unit) : '—' }}</td>
                                        <td>{{ MembershipWords::money($one->amount) }}</td>
                                        <td>{{ StoreWords::recurringTerm($one->term) }}</td>
                                        <td><x-status :tone="ItemWords::stateTone($one->state)">{{ ItemWords::state($one->state) }}</x-status></td>
                                        <td>{{ MembershipWords::day($one->paidThrough) }}</td>
                                    </tr>
                                @endforeach
                            </x-table>
                        @endif
                        @if (! $recurring instanceof ShownRefusal)
                            <x-admin.pager :list="$recurring" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$recurringCursor !== null ? route('admin.store.show', [...$recurringKept, ...$fromList]) : null"
                                           :previous="$recurring->previousCursor !== null ? route('admin.store.show', [...$recurringKept, ...$fromList, 'cursor' => $recurring->previousCursor]) : null"
                                           :next="$recurring->nextCursor !== null ? route('admin.store.show', [...$recurringKept, ...$fromList, 'cursor' => $recurring->nextCursor]) : null" label="Pages of the recurring items" />
                        @endif
                    </x-list-bar.results>
                </section>
            </x-record-section>
            @endif
            @if ($waitlist !== null)
            <x-record-section id="itemWaitlistSection" title="Waitlist" testid="sectionWaitlist">
                <x-card title="Waiting or offered" id="waitlistTitle" flush testid="waitlist" :level="3">
                    @if ($waitlist instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$waitlist" /></div>
                    @elseif ($waitlist === [])
                        <x-empty testid="noWaitlist">Nobody is waiting.</x-empty>
                    @else
                        <x-table label="Waitlist" :headings="['Position', 'Person', 'Status', 'Joined']">
                            @foreach ($waitlist as $entry)
                                <tr data-testid="waitlistRow">
                                    <td>{{ $entry->position ?? '—' }}</td>
                                    <td><x-person-link :id="$entry->person->id" :name="$entry->person->name" /></td>
                                    <td>{{ StoreWords::waitlistState($entry->state) }}</td>
                                    <td><x-moment :at="$entry->createdAt" /></td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
            </x-record-section>
            @endif
        @endunless
    </div>
</x-layouts.admin>
