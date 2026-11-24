{{--
    Grant, from a certification's page (App\Http\Controllers\Admin\Certifications\FindCertificationHolder,
    CERT-4): a search of the roll for the person to grant $certification to. Where $maySearch says the
    caller may search the roll, the box is Name or email with Search, sent to this page; each person found
    ($found, a page of listPeople, null before a search) is a link to their page, with their email address
    where the API answers it, and Grant, which opens the form on their page that grants it, with this
    certification chosen; its save goes on to the certification's page, so it names no part of this one.
    A refused search is shown under the box, in the server's words. Where the caller may not search the
    roll, the box and Search are drawn disabled, and the box's hint is the kit's sentence and one that
    says to grant it from the person's page.

    The certification's page opens it in a modal that stays open while a search, a page of the people
    found, or the form that grants it is drawn in it (data-mh-modal-stays); that form's save closes it and
    redraws the holders on the page under it. With script off it is a page of its own, and Cancel leads
    back to the certification.
--}}
@use('App\Http\Controllers\Admin\Certifications\FindCertificationHolder')
@use('App\Http\Controllers\Admin\Certifications\ShowGrantCertification')
@use('App\Support\Kit\NoPermission')
@php($elsewhere = $maySearch ? null : "Open the person's page and grant it from their Certifications card.")
<x-layouts.admin :title="'Grant '.$certification->name" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ 'Grant '.$certification->name }}" data-mh-modal-title-id="findHolderTitle" aria-labelledby="findHolderTitle" data-testid="findHolderBody">
        <header class="mh-modal__header">
            <h1 class="mh-modal__title" id="findHolderTitle">Grant {{ $certification->name }}</h1>
        </header>
        <x-card title="Find a person" id="findTitle">
            <form method="get" action="{{ route('admin.certifications.holders.find', ['certificationId' => $certification->id]) }}" role="search" aria-label="Find a person">
                <label class="form-label" for="find">Name or email</label>
                <div class="input-group">
                    <input type="search" class="form-control" id="find" name="{{ FindCertificationHolder::FIND }}" value="{{ $find ?? '' }}" autocomplete="off" data-testid="findPerson" {{ $maySearch ? '' : 'disabled' }} @if ($elsewhere !== null) aria-describedby="findHint" @endif>
                    <x-permitted-action operation="listPeople" label="Search" testid="searchPeople">
                        <button type="submit" class="btn btn-primary" data-testid="searchPeople">Search</button>
                    </x-permitted-action>
                </div>
                @if ($elsewhere !== null)
                    <div class="form-hint" id="findHint" data-testid="noSearch">{{ NoPermission::WORDS }} {{ $elsewhere }}</div>
                @endif
            </form>
        </x-card>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        @if ($found !== null)
            <x-card title="Results" id="foundTitle" part="foundList" testid="found" flush>
                @if ($found->items === [])
                    <x-empty icon="user">No results.</x-empty>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($found->items as $person)
                            <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="foundPerson">
                                <span class="me-auto">
                                    <a href="{{ route('admin.people.show', ['personId' => $person->id]) }}">{{ $person->displayName }}</a>
                                    @if (is_string($person->email))
                                        <span class="text-secondary d-block">{{ $person->email }}</span>
                                    @endif
                                </span>
                                <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.certifications.create', ['personId' => $person->id, ShowGrantCertification::CHOSEN => $certification->id]) }}" data-mh-modal data-mh-page data-testid="grantTo">Grant<span class="visually-hidden"> to {{ $person->displayName }}</span></a>
                            </li>
                        @endforeach
                    </ul>
                @endif
                <x-admin.pager target="foundList" :cursor="$found->nextCursor" :name="FindCertificationHolder::CURSOR" :filters="[FindCertificationHolder::FIND]" label="Pages of the people found" :footer="true" />
            </x-card>
        @endif
        <footer class="mh-modal__actions">
            <a class="btn btn-link" href="{{ route('admin.certifications.show', ['certificationId' => $certification->id]) }}" data-mh-modal-close>Cancel</a>
        </footer>
    </section>
</x-layouts.admin>
