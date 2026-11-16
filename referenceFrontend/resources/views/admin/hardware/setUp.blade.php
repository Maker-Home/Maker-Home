{{--
    A set-up code just made (App\Http\Controllers\Admin\Hardware\AddHardware and StartSetUp): its text,
    shown on this page and on no other, and when it stops working. Nothing keeps it. $name is what the
    piece is called where the page that answers knows it. This is always a whole page, the answer to the
    press that sent the form, and never a modal's page: it holds no part a modal could take, so it cannot
    be opened again. The code is shown as a QR picture the server drew, which holds exactly the code and
    which the reader scans from the screen, and as text, which a person types on the hardware's own set-up
    page. The picture is drawn large, to be scanned from a screen at arm's length.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin :title="$heading" width="reading">
    <x-page-header :title="$heading">{{ $name ?? '' }}</x-page-header>
    <section class="card" aria-labelledby="setUpTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="setUpTitle">The set-up code</h2></div>
        <div class="card-body">
            <div class="alert alert-warning" role="status">Scan this code at the reader, or type it on its set-up page. It works once, for ten minutes, until {{ $moments->show($setUp->expiresAt) }}. It is shown this once and never again.</div>
            <p class="mb-2">Hold this picture up to the reader.</p>
            <p><img class="mh-set-up-qr" src="data:image/svg+xml;base64,{{ base64_encode($setUp->qrCode) }}" alt="The set-up code as a QR code, to hold up to the reader" data-testid="setUpQr"></p>
            <label class="form-label" for="setUpCode">The code</label>
            <input type="text" class="form-control font-monospace" id="setUpCode" value="{{ $setUp->code }}" readonly autocomplete="off" spellcheck="false" data-testid="setUpCode">
        </div>
        <div class="card-footer"><a class="btn btn-primary" href="{{ route('admin.hardware.index') }}">Back to the hardware</a></div>
    </section>
</x-layouts.admin>
