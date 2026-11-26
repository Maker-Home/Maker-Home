{{--
    One item of the Store (App\Http\Controllers\Admin\Store\ShowItem, SVC-1, SVC-4, SVC-6, SVC-12, POR-20):
    $item is the item, with its type, its prices and its status under its name. $units is a page of its units,
    a refusal, or null where the card is not drawn (an item with no numbered units, or a person who may not see
    units), with $cursor the page's cursor (ShowItem::UNITS_CURSOR); each row names the unit's number, which leads to the unit's page,
    where it is, whether it is free, held or retired, and who holds a held one ($holders, by the unit's id).
    $recurring is a page of the item's recurring items under the list's filters, a refusal, or null where the
    person may not list them, drawn under the list's bar ($bar, <x-list-bar>), with a refusal of a saved view's
    form above the bar; Apply, a view, Clear all and the list's pages redraw the bar and the rows in place ($kept is the item and the
    list's filters, $recurringCursor the list's page). Each row
    names the person, which opens the recurring item, the unit, the amount, the term, the status and the
    paid-through day. $waitlist is the entries waiting or offered, a refusal, or null where the item has no
    waitlist. Under the units, for an item with numbered units and a person the item's answer gives its
    included units, what plans, roles and certifications include its units, or that none does (IncludedWords::itemLine). Edit, and Add a unit and each unit's Edit (for an item with numbered units), each open its form
    in a modal. The card Pictures shows the item's pictures small, in order, each with Make first (but the
    first), which carries the item's version tag as it was read (App\Support\Admin\RecordTags), and Remove behind its "are you sure", and the form Add a picture, which sends $pictureKey once,
    with its limits under the field and a refusal of the file in the API's words. Its field is a picture
    field (App\Enums\PictureField, public/assets/camera.js, which this page loads, with
    public/assets/formFits.js, which Edit's form shows and hides its fields by): a chosen picture longer
    than the kit draws one, or larger in bytes than the API takes, is made smaller in the browser before it
    is sent. Each of these is drawn
    disabled, with the kit's sentence, for a person who may not make the call it makes; the picture form's field inside a disabled
    fieldset where $mayAddPicture is false. On a
    phone each table is a stack of blocks.

    Every press acts in place (public/assets/parts.js), with its sentence as the notice: Edit's save redraws
    the header with the description and the line of what includes its units (ShowItem::EDITED); Add a unit's and a unit's Edit redraw the units (itemUnits),
    drawn empty where the item has none; Make first, Remove and Add a picture redraw the pictures
    (itemPictures), with a refusal inside them. Remove keeps its "are you sure".
--}}
@use('App\Enums\PictureField')
@use('App\Http\Controllers\Admin\Store\AddItemPicture')
@use('App\Support\Admin\IncludedWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\StoreWords')
@use('App\Support\Api\ShownRefusal')
@php
    $notArrived = app(\App\Support\Kit\FileUploads::class)->notArrived();
@endphp
<x-layouts.admin :title="$item->name">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <div id="itemHead" data-mh-part>
        <x-page-header :title="$item->name" :back="route('admin.store.index')" back-label="Store">
            <span data-testid="itemSummary">{{ StoreWords::type($item) }} · {{ StoreWords::prices($item->prices) }} · {{ StoreWords::status($item) }}</span>
            <x-slot:actions>
                @if ($item->numbered)
                    <x-permitted-action operation="addItemUnit" label="Add a unit" testid="addUnit">
                        <a class="btn btn-outline-primary" href="{{ route('admin.store.units.new', ['itemId' => $item->id]) }}" data-mh-modal data-mh-target="itemUnits" data-testid="addUnit">Add a unit</a>
                    </x-permitted-action>
                @endif
                <x-permitted-action operation="changeItem" label="Edit" testid="editItem">
                    <a class="btn btn-primary" href="{{ route('admin.store.edit', ['itemId' => $item->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Store\ShowItem::EDITED }}" data-testid="editItem">Edit</a>
                </x-permitted-action>
            </x-slot:actions>
        </x-page-header>
        @if ($item->description !== null)
            <p data-testid="itemDescription">{{ $item->description }}</p>
        @endif
    </div>
    @include('admin.shared.done')
    <div class="d-grid gap-3 mh-item-cards">
        <x-card title="Pictures" id="picturesTitle" part="itemPictures" testid="pictures">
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
                                            <button type="submit" class="btn btn-sm btn-outline-primary">Make first<span class="visually-hidden"> picture {{ $loop->iteration }}</span></button>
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
            <form method="post" action="{{ route('admin.store.pictures.add', ['itemId' => $item->id]) }}" enctype="multipart/form-data" data-mh-file-not-arrived="{{ $notArrived }}" class="mt-3" data-testid="addPicture" data-mh-target="itemPictures">
                @csrf
                <fieldset {{ $mayAddPicture ? '' : 'disabled' }}>
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $pictureKey }}">
                    <label class="form-label" for="item-picture">Picture</label>
                    <div class="d-flex flex-wrap gap-2">
                        <input type="file" @class(['form-control', 'w-auto', 'is-invalid' => $faults->refusalFor(AddItemPicture::FORM) !== null]) id="item-picture" name="{{ AddItemPicture::FILE_FIELD }}"
                               accept="image/jpeg,image/png,image/webp" aria-describedby="item-picture-hint" required data-testid="pictureFile"
                               data-mh-picture data-mh-picture-bytes="{{ PictureField::ItemPicture->mostBytes() }}" data-mh-picture-side="{{ PictureField::ItemPicture->longestSide() }}">
                        <x-permitted-action operation="addItemPicture" label="Add a picture" testid="addPictureSubmit">
                            <button type="submit" class="btn btn-primary" data-testid="addPictureSubmit">Add a picture</button>
                        </x-permitted-action>
                    </div>
                    <div class="form-hint" id="item-picture-hint">JPEG, PNG or WebP, up to 10 MB. Shown to everyone who can see the item.</div>
                </fieldset>
            </form>
        </x-card>
        <div id="itemUnits" data-mh-part>
            @if ($units !== null)
                <x-card title="Units" id="unitsTitle" part="unitsList" flush testid="units">
                    @if ($units instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$units" /></div>
                    @elseif ($units->items === [])
                        <x-empty testid="noUnits">No units yet.</x-empty>
                    @else
                        <x-table label="Units" :headings="['Number', 'Location', 'Status', 'Assigned to', 'Edit']" actions>
                            @foreach ($units->items as $unit)
                                @php($holder = $holders[$unit->id] ?? null)
                                <tr data-testid="unitRow">
                                    <td><a href="{{ route('admin.store.unit', ['itemUnitId' => $unit->id]) }}" data-testid="unitNumber">{{ $unit->number }}</a></td>
                                    <td>{{ $unit->location }}</td>
                                    <td><span @class(['badge', 'bg-success-lt' => ItemWords::unitState($unit) === 'Free', 'bg-info-lt' => ItemWords::unitState($unit) === 'Held', 'bg-secondary-lt' => ItemWords::unitState($unit) === 'Deleted']) data-testid="unitStatus">{{ ItemWords::unitState($unit) }}</span></td>
                                    <td>
                                        @if ($holder !== null)
                                            <a href="{{ route('admin.store.recurring', ['recurringItemId' => $holder->id]) }}" data-testid="unitHolder">{{ $holder->holder->name }}</a>
                                            <div class="text-secondary small">{{ ItemWords::state($holder->state) }}</div>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>
                                        @if ($unit->retiredAt === null)
                                            <x-permitted-action operation="changeItemUnit" label="Edit" testid="editUnit" small>
                                                <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.store.unit.edit', ['itemUnitId' => $unit->id]) }}" data-mh-modal data-mh-target="itemUnits" data-testid="editUnit">Edit<span class="visually-hidden"> unit {{ $unit->number }}</span></a>
                                            </x-permitted-action>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @if (! $units instanceof ShownRefusal)
                        <x-admin.pager :list="$units" target="unitsList" footer :first="$cursor !== null ? route('admin.store.show', ['itemId' => $item->id, ...$kept]) : null" :previous="$units->previousCursor !== null ? route('admin.store.show', ['itemId' => $item->id, ...$kept, \App\Http\Controllers\Admin\Store\ShowItem::UNITS_CURSOR => $units->previousCursor]) : null" :next="$units->nextCursor !== null ? route('admin.store.show', ['itemId' => $item->id, ...$kept, \App\Http\Controllers\Admin\Store\ShowItem::UNITS_CURSOR => $units->nextCursor]) : null" label="Pages of the units" />
                    @endif
                </x-card>
            @endif
        </div>
        <div id="itemIncluded" data-mh-part>
            @if ($item->numbered && IncludedWords::itemLine($item) !== null)
                <p class="mb-0" data-testid="itemIncluded">{{ IncludedWords::itemLine($item) }}</p>
            @endif
        </div>
        @if ($recurring !== null)
            <section class="card" aria-labelledby="recurringTitle" data-testid="recurring">
                <div class="card-header">
                    <h2 class="card-title" id="recurringTitle">Recurring</h2>
                </div>
                <div class="card-body">
                    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
                    <x-list-bar :bar="$bar" label="Recurring" />
                </div>
                <x-list-bar.results>
                    @if ($recurring instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$recurring" /></div>
                    @elseif ($recurring->items === [] && $kept === ['itemId' => $item->id])
                        <x-empty testid="noRecurring">Nothing recurring yet.</x-empty>
                    @elseif ($recurring->items === [])
                        <x-empty testid="noRecurringMatch">No recurring item matches these filters.</x-empty>
                    @else
                        <x-table label="Recurring" :headings="['Person', 'Unit', 'Amount', 'Term', 'Status', 'Paid through']">
                            @foreach ($recurring->items as $one)
                                <tr data-testid="recurringRow">
                                    <td><a href="{{ route('admin.store.recurring', ['recurringItemId' => $one->id]) }}" data-testid="openRecurring">{{ $one->holder->name }}</a></td>
                                    <td>{{ $one->unit !== null ? ItemWords::unit($one->unit) : '—' }}</td>
                                    <td>{{ MembershipWords::money($one->amount) }}</td>
                                    <td>{{ StoreWords::recurringTerm($one->term) }}</td>
                                    <td><span class="badge {{ ItemWords::stateBadge($one->state) }}">{{ ItemWords::state($one->state) }}</span></td>
                                    <td>{{ MembershipWords::day($one->paidThrough) }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @if (! $recurring instanceof ShownRefusal)
                        <x-admin.pager :list="$recurring" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$recurringCursor !== null ? route('admin.store.show', $kept) : null"
                                       :previous="$recurring->previousCursor !== null ? route('admin.store.show', [...$kept, 'cursor' => $recurring->previousCursor]) : null"
                                       :next="$recurring->nextCursor !== null ? route('admin.store.show', [...$kept, 'cursor' => $recurring->nextCursor]) : null" label="Pages of the recurring items" />
                    @endif
                </x-list-bar.results>
            </section>
        @endif
        @if ($waitlist !== null)
            <x-card title="Waitlist" id="waitlistTitle" flush testid="waitlist">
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
        @endif
    </div>
</x-layouts.admin>
