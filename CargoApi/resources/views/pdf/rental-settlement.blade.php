<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Truck settlement {{ $number }}</title>
    <style>
        @page { margin: {{ $fixed ? '9mm 10mm 17mm' : '19mm 19mm 22mm' }}; }
        body { margin: 0; font: 10pt 'DejaVu Sans', sans-serif; color: #1b3045; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        tr, .keep { page-break-inside: avoid; }
        td, th { padding: 0; text-align: left; vertical-align: top; overflow-wrap: break-word; }
        .right { text-align: right; }
        .num { white-space: nowrap; text-align: right; }
        .brand td { vertical-align: middle; padding-bottom: 15pt; border-bottom: 1pt solid #16588a; }
        .brand img { max-height: 48pt; max-width: 175pt; }
        .issuer { font-size: 8pt; line-height: 1.45; color: #516275; }
        .issuer strong { display: block; color: #1b3045; font-size: 9.5pt; }
        .title td { vertical-align: middle; padding: 23pt 0 20pt; }
        h1 { font-size: 18pt; margin: 0; letter-spacing: -0.5pt; }
        .title .right { font-size: 10pt; color: #16588a; }
        .facts td { padding: 5pt 0; }
        .facts td:first-child { width: 29%; color: #52667a; }
        .blank { display: block; width: 80%; height: 13pt; border-bottom: 0.6pt solid #8696a6; }
        .items { margin-top: 20pt; }
        .items th { border-bottom: 1pt solid #16588a; color: #16588a; font-size: 9pt; padding: 7pt 0; }
        .items td { padding: 10pt 0; border-bottom: 0.6pt solid #dae2ea; }
        .totals { width: 58%; margin: 8pt 0 0 auto; }
        .totals td { padding: 4pt 0; }
        .paid { font-weight: bold; color: #124e7e; font-size: 11pt; }
        .words { margin: 18pt 0 0; color: #52667a; font-size: 9pt; line-height: 1.5; }
        .words strong { color: #1b3045; }
        .payment { margin-top: 20pt; border-top: 0.6pt solid #dae2ea; }
        .payment td { padding: 12pt 0 0; }
        small { display: block; font-size: 8.5pt; color: #52667a; margin-bottom: 4pt; }
        .pending { color: #874900; font-weight: bold; font-size: 9pt; margin: 14pt 0 0; }
        .amount { margin: 16pt 0 24pt; padding: 15pt 0; border-top: 0.6pt solid #ccd8e4; border-bottom: 0.6pt solid #ccd8e4; }
        .amount strong { font-size: 20pt; color: #124e7e; }
        .amount div { margin-top: 3pt; }
        .ack { font-size: 11pt; line-height: 1.8; margin: 0 0 17pt; }
        .sign { margin-top: 62pt; }
        .sign td { text-align: center; font-size: 9pt; }
        .sign strong { display: block; border-top: 0.7pt solid #6d8094; padding-top: 7pt; }
        .sign small { margin-top: 2pt; font-size: 8pt; }
        footer { position: fixed; bottom: -36pt; left: 0; right: 0; border-top: 0.6pt solid #dae2ea; padding-top: 7pt; font-size: 8pt; color: #52667a; }
        .activity { font-size: 7.5pt; margin-top: 10pt; color: #18151a; }
        .activity th, .activity td { padding: 1.25pt 2pt; border: 0.5pt solid #332d37; vertical-align: middle; }
        .activity th { background: #f3f0f4; }
        @include('pdf.trip-grid-styles')
        .grid-title { margin: 6pt 0 0; font-size: 8pt; }
        .trips, .grid-title { color: #18151a; }
        .subtotal { background: #60385d; color: white; font-weight: bold; }
        .subtotal .num { background: #fff37a; color: #18151a; }
        @if (! $branded)
        .title td { padding: 0 0 5pt; border-bottom: 1pt solid #16588a; }
        .title { margin-bottom: 4pt; }
        @endif
        @if ($fixed)
        .rent { background: #fff37a; border: 0.6pt solid #332d37; color: #18151a; font-weight: bold; margin-top: 10pt; }
        .rent td { padding: 6pt; }
        .facts td { padding: 2pt 0; font-size: 9pt; }
        .items, .payment, .words { margin-top: 5pt; }
        .items td, .items th, .payment td { padding: 2pt; font-size: 9pt; }
        .totals { margin-top: 3pt; }
        .totals td { padding: 2pt 4pt; }
        .sign { margin-top: 26pt; }
        .ack { margin-top: 25pt; }
        .sign.receipt { margin-top: 52pt; }
        @endif
        .page:before { content: counter(page); }
    </style>
</head>
<body>
@php
    $money = static fn (int $cents) => 'PHP '.number_format($cents / 100, 2);
    $contact = implode('  |  ', array_filter([$company->contact_phone, $company->contact_email]));
@endphp
<footer>
    <table><tr>
        <td>{{ $fixed ? 'Truck rental' : 'Owner payout' }} &nbsp; / &nbsp; {{ $number }}</td>
        <td class="right">Page <span class="page"></span></td>
    </tr></table>
</footer>
@foreach ($fixed ? ['Statement of Account'] : ['Statement of Account', 'Acknowledgement Receipt'] as $title)
    @if ($branded)
    <table class="brand" @if (!$loop->first) style="page-break-before: always" @endif>
        <tr>
            <td style="width:40%">
                @if ($logo)<img src="{{ $logo }}" alt="{{ $company->name }}">@endif
            </td>
            <td class="issuer right">
                <strong>{{ $company->name }}</strong>
                @if ($company->address)<div>{{ $company->address }}</div>@endif
                @if ($contact)<div>{{ $contact }}</div>@endif
                @if ($company->tin)<div>TIN {{ $company->tin }}</div>@endif
            </td>
        </tr>
    </table>
    @endif
    @if ($fixed && $loop->first)
    <h1 style="text-align:center; font-size:12pt; margin-bottom:5pt">{{ $title }}</h1>
    @else
    <table class="title" @if (!$branded && !$loop->first) style="page-break-before: always" @endif><tr>
        <td style="width:72%"><h1>{{ $title }}</h1></td>
        <td class="right"><small>{{ $pending ? 'Sent on' : 'Payment date' }}</small>{{ $date }}</td>
    </tr></table>
    @endif
    @if ($pending)
        <p class="pending">Pending clearance. Sign only after the funds have been received.</p>
    @endif
    @if ($loop->first)
        @if ($fixed)
        <table class="facts">
            <tr>
                <td style="width:19%">Statement number</td><td style="width:38%"><strong>{{ $number }}</strong></td>
                <td style="width:15%">Payment date</td><td class="right">{{ $date }}</td>
            </tr>
            <tr>
                <td>Owner / Payee</td>
                <td>@if ($payee)<strong>{{ $payee }}</strong>@else<span class="blank"></span>@endif</td>
                <td style="width:15%">Rental period</td><td class="right">{{ $period }}</td>
            </tr>
            <tr>
                <td>Truck plate</td>
                <td><strong>{{ $plate ?: '__________________' }}</strong>@if ($vehicle) &nbsp; · &nbsp; {{ $vehicle }}@endif</td>
                <td>{{ $due ? 'Due date' : '' }}</td><td class="right">{{ $due }}</td>
            </tr>
        </table>
        @else
        <table class="facts">
            <tr><td>Owner / Payee</td><td>@if ($payee)<strong>{{ $payee }}</strong>@else<span class="blank"></span>@endif</td></tr>
            <tr><td>Truck plate</td><td><strong>{{ $plate ?: '__________________' }}</strong>@if ($vehicle) &nbsp; · &nbsp; {{ $vehicle }}@endif</td></tr>
            <tr><td>Billing period</td><td>{{ $period }}</td></tr>
            @if ($due)<tr><td>Due date</td><td>{{ $due }}</td></tr>@endif
        </table>
        @endif
        @if ($fixed && ($trips || $costs))
            @include('pdf.trip-grid', [
                'rental' => true,
                'rows' => collect($trips),
                'rateTotal' => $trips && collect($trips)->every(fn ($trip) => ($trip['currency'] ?: 'PHP') === 'PHP' && $trip['price'] !== null)
                    ? $money(array_sum(array_column($trips, 'price'))) : '',
            ])
            <table><tr><td style="width:40%">
                <table class="activity">
                    <thead><tr><th style="width:70%">Operating expenses · Full month</th><th class="num">Amount</th></tr></thead>
                    <tbody>
                    @if ($tripCosts)
                    @foreach ($tripCosts as $label => $cents)
                        <tr><td>{{ $label }}</td><td class="num">{{ $money($cents) }}</td></tr>
                    @endforeach
                    <tr style="background:#f3f0f4; font-weight:bold"><td>Trip subtotal</td><td class="num">{{ $money(array_sum($tripCosts)) }}</td></tr>
                    @endif
                    @foreach ($costs as $label => $cents)
                        <tr><td>{{ $label }}</td><td class="num">{{ $money($cents) }}</td></tr>
                    @endforeach
                    <tr class="subtotal"><td>Total expenses excluding rent</td><td class="num">{{ $money(array_sum($tripCosts) + array_sum($costs)) }}</td></tr>
                    </tbody>
                </table>
            </td><td style="width:3%"></td><td>
        @endif
        <div class="{{ $fixed ? 'keep' : '' }}">
        @if ($fixed)
            <table class="rent"><tr><td>Monthly rent</td><td class="num">Paid &nbsp; {{ $money($amount) }}</td></tr></table>
        @else
        <table class="items">
            <thead><tr>
                <th style="width:43%">Description</th>
                <th style="width:28%">{{ $fixed ? 'Quantity' : 'Date / Plate' }}</th>
                <th class="num">Amount</th>
            </tr></thead>
            <tbody>
            @foreach ($items as [$label, $detail, $cents])
                <tr><td>{{ $label }}</td><td>{{ $detail }}</td><td class="num">{{ $money($cents) }}</td></tr>
            @endforeach
            </tbody>
        </table>
        @endif
        <div class="keep">
            @unless ($fixed)
            <table class="totals">
                <tr class="paid"><td>{{ $pending ? 'In transit' : 'Amount paid' }}</td><td class="num">{{ $money($amount) }}</td></tr>
                @unless ($pending)<tr><td>Balance</td><td class="num">{{ $money(0) }}</td></tr>@endunless
            </table>
            @endunless
            <p class="words">Amount in words &nbsp; <strong>{{ $words }}</strong></p>
            <table class="payment"><tr>
                <td style="width:46%"><small>Reference</small>{{ $reference ?: $number }}</td>
                <td><small>Funding source</small>{{ $source }}</td>
                <td class="right"><small>{{ $method ? 'Method' : 'Status' }}</small>{{ $method ?: ($pending ? 'In transit' : 'Paid') }}</td>
            </tr></table>
            <table class="sign"><tr>
                <td><strong>Prepared by</strong><small>Name and signature</small></td>
                <td style="width:12%"></td>
                <td><strong>Approved by</strong><small>Name and signature</small></td>
            </tr></table>
        </div>
        </div>
        @if ($fixed && ($trips || $costs))
            </td></tr></table>
        @endif
    @else
        <p class="ack">By signing below, I acknowledge receipt of the following payment
            @if ($branded)from <strong>{{ $company->name }}</strong>@endif for {{ $fixed ? 'truck rental' : 'the owner payout' }} covering {{ $period }}.</p>
        <div class="amount">
            <strong>{{ $money($amount) }}</strong>
            <div>{{ $words }}</div>
        </div>
        <table class="facts">
            @if ($payee)<tr><td>Payee</td><td><strong>{{ $payee }}</strong></td></tr>@endif
            <tr><td>Truck plate</td><td>{{ $plate ?: '__________________' }}</td></tr>
            <tr><td>Reference</td><td>{{ $reference ?: $number }}</td></tr>
            @if ($method)<tr><td>Method</td><td>{{ $method }}</td></tr>@endif
        </table>
        @foreach (['Received by', 'Released by'] as $role)
            <table class="sign receipt"><tr>
                <td style="width:58%"><strong>{{ $role }}</strong><small>Printed name and signature</small></td>
                <td style="width:11%"></td>
                <td><strong>{{ $loop->first ? 'Date received' : 'Date released' }}</strong></td>
            </tr></table>
        @endforeach
    @endif
@endforeach
</body>
</html>
