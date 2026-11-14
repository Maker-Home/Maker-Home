{{--
    The person's profile (App\Http\Controllers\Portal\Profile\ShowProfile): their guardians when the record
    names any, their contact details and emergency contact, and their children when they are a guardian.
--}}
<x-layouts.portal title="Profile">
    <div class="page-header d-print-none">
        <h1 class="page-title">Profile</h1>
    </div>
    <div class="row row-cards">
        @if (($person->guardians ?? []) !== [])
            <div class="col-12">
                <section class="card" aria-labelledby="guardiansTitle" data-testid="guardians">
                    <div class="card-header"><h2 class="card-title" id="guardiansTitle">Your guardians</h2></div>
                    <div class="list-group list-group-flush">
                        @foreach ($person->guardians as $guardian)
                            <div class="list-group-item">
                                <div class="fw-bold">{{ $guardian->name }}</div>
                                @if ($guardian->email !== null)
                                    <div><a href="mailto:{{ $guardian->email }}">{{ $guardian->email }}</a></div>
                                @endif
                                @if ($guardian->phone !== null)
                                    <div><a href="tel:{{ $guardian->phone }}">{{ $guardian->phone }}</a></div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            </div>
        @endif
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="detailsTitle">
                <div class="card-header"><h2 class="card-title" id="detailsTitle">Your contact details</h2></div>
                <div class="card-body">
                    @include('portal.shared.feedback', ['form' => \App\Http\Controllers\Portal\Profile\UpdateProfile::FORM])
                    @include('portal.profile.detailsForm', ['form' => \App\Http\Controllers\Portal\Profile\UpdateProfile::FORM, 'action' => route('portal.profile.update')])
                </div>
            </section>
        </div>
        @if (($person->guardianOf ?? []) !== [])
            <div class="col-12 col-lg-5">
                <section class="card" aria-labelledby="childrenTitle" data-testid="children">
                    <div class="card-header"><h2 class="card-title" id="childrenTitle">Your children</h2></div>
                    <div class="list-group list-group-flush">
                        @foreach ($person->guardianOf as $child)
                            <a class="list-group-item list-group-item-action" href="{{ route('portal.profile.child', ['personId' => $child->id]) }}">{{ $child->name }}<span class="visually-hidden">: their contact details</span></a>
                        @endforeach
                    </div>
                </section>
            </div>
        @endif
    </div>
</x-layouts.portal>
