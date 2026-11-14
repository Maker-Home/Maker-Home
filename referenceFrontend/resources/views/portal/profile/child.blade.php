{{--
    A child's contact details and emergency contact, kept by their guardian
    (App\Http\Controllers\Portal\Profile\ShowChild).
--}}
<x-layouts.portal :title="$child->name">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $child->name }}</h1>
    </div>
    <section class="card" aria-labelledby="childDetailsTitle">
        <div class="card-header"><h2 class="card-title" id="childDetailsTitle">Their contact details</h2></div>
        <div class="card-body">
            @include('portal.shared.feedback', ['form' => \App\Http\Controllers\Portal\Profile\UpdateChild::FORM])
            @include('portal.profile.detailsForm', ['form' => \App\Http\Controllers\Portal\Profile\UpdateChild::FORM, 'person' => $child, 'own' => false, 'action' => route('portal.profile.updateChild', ['personId' => $child->id])])
        </div>
    </section>
    <p class="mt-3"><a href="{{ route('portal.profile') }}">Back to your profile</a></p>
</x-layouts.portal>
