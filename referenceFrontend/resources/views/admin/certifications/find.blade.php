{{--
    Grant, from a certification's page (App\Http\Controllers\Admin\Certifications\FindCertificationHolder,
    CERT-4): a search of the roll for the person to grant $certification to. Where $maySearch says the
    caller may search the roll, the box is the kit's combobox, Name or email, whose source is this page: as
    a person types it asks the page by POST and shows the rows it draws under the box. Each person found
    ($found, a page of listPeople, null before a search) is a row with their name, a link to their page,
    their email address where the API answers it, and Grant, which opens the form on their page that grants
    it, with this certification chosen; its save goes on to the certification's page, so it names no part
    of this one. A refused search is drawn in place of the rows, in the server's words. Where the caller may
    not search the roll, the box and Search are drawn disabled, and the box's hint is the kit's sentence and
    one that says to grant it from the person's page.

    The certification's page opens it in a modal that stays open while a search, a page of the people
    found, or the form that grants it is drawn in it (data-mh-modal-stays); that form's save closes it and
    redraws the holders on the page under it. With script off it is a page of its own, Search draws the rows
    under the box with their pages, and Cancel leads back to the certification.
--}}
@use('App\Http\Controllers\Admin\Certifications\FindCertificationHolder')
@use('App\Http\Controllers\Admin\Certifications\ShowGrantCertification')
@use('App\Support\Kit\NoPermission')
@use('App\Support\Search\TypedWords')
@php($elsewhere = $maySearch ? null : NoPermission::WORDS." Open the person's page and grant it from their Certifications card.")
<x-layouts.admin :title="'Grant '.$certification->name" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ 'Grant '.$certification->name }}" data-mh-modal-title-id="findHolderTitle" aria-labelledby="findHolderTitle" data-testid="findHolderBody">
        <x-modal-header :title="'Grant '.$certification->name" id="findHolderTitle" />
        <x-combobox :source="route('admin.certifications.holders.find', ['certificationId' => $certification->id])" label="Name or email" :words="$words" operation="listPeople" :why-off="$elsewhere" id="find" testid="findPerson" />
        <div id="findResults" data-mh-part>
            @if ($found !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found?->nextCursor !== null" testid="found">
                    @foreach ($found->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" testid="foundPerson">
                            <x-button small :href="route('admin.people.certifications.create', ['personId' => $person->id, ShowGrantCertification::CHOSEN => $certification->id])" :of="'to '.($person->displayName)" modal data-mh-combobox-act testid="grantTo" data-mh-page>Grant</x-button>
                        </x-combobox.row>
                    @endforeach
                    @if ($found !== null)
                        <x-slot:pager><x-admin.pager target="findResults" :list="$found" :cursor="$found->nextCursor" :name="FindCertificationHolder::CURSOR" :filters="[TypedWords::FIELD]" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="route('admin.certifications.show', ['certificationId' => $certification->id])" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
