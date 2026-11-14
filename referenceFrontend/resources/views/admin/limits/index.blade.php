{{-- Who is over a rate limit now (App\Http\Controllers\Admin\Limits\ListRateLimitHits), by class and a page at a time. --}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin title="Rate limits">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col"><h1 class="page-title">Rate limits</h1></div>
            <div class="col-auto"><a class="btn btn-outline-secondary" href="{{ route('admin.limits.blocked') }}">Blocked addresses</a></div>
        </div>
    </div>
    <section class="card mb-3" aria-labelledby="limitFilterTitle">
        <div class="card-header"><h2 class="card-title" id="limitFilterTitle">Show</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.limits.index') }}" class="row g-2 align-items-end">
                <div class="col-12 col-sm-8">
                    <label class="form-label" for="rateLimitClass">Limit</label>
                    <select class="form-select" id="rateLimitClass" name="rateLimitClass">
                        <option value="" @selected($rateLimitClass === null)>Every limit</option>
                        @foreach (\App\ApiClient\RateLimitClass::cases() as $class)
                            <option value="{{ $class->value }}" @selected($rateLimitClass === $class->value)>{{ $class->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-sm-4"><button type="submit" class="btn btn-outline-primary w-100">Show these</button></div>
            </form>
        </div>
    </section>
    <section class="card" aria-labelledby="hitsTitle" data-testid="rateLimitHits">
        <div class="card-header"><h2 class="card-title" id="hitsTitle">Over a limit now</h2></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="Who is over a limit, which scrolls sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr><th scope="col">Limit</th><th scope="col">Counted by</th><th scope="col">Who</th><th scope="col">Since</th><th scope="col">Waits</th></tr>
                </thead>
                <tbody>
                    @forelse ($hits->items as $hit)
                        <tr>
                            <td>{{ $hit->rateLimitClass }}</td>
                            <td>{{ $hit->countedBy instanceof \BackedEnum ? $hit->countedBy->value : $hit->countedBy }}</td>
                            <td class="text-break"><code>{{ $hit->subject }}</code></td>
                            <td>{{ $moments->show($hit->limitedSince) }}</td>
                            <td>{{ $hit->waitSeconds }} seconds</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Nobody is over a limit now.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer"><x-admin.pager :cursor="$hits->nextCursor" label="Pages of who is over a limit" /></div>
    </section>
</x-layouts.admin>
