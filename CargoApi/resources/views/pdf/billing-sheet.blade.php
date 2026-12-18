<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Billing invoice</title>
    <style>
        @page { margin: 8mm; }
        body { font: 8pt 'DejaVu Sans', sans-serif; color: #18151a; }
        h1, p { margin: 0; }
        .issuer { text-align: center; margin-bottom: 5pt; }
        .issuer-name { font-size: 12pt; font-weight: bold; text-transform: uppercase; }
        h1 { font-size: 10pt; margin-top: 4pt; }
        .section + .section { page-break-before: always; }
        table { border-collapse: collapse; width: 100%; }
        .meta { margin-bottom: 4pt; }
        .meta td { width: 68%; vertical-align: top; }
        .meta .right { width: 32%; }
        .grid-title { text-align: center; border: 0.6pt solid #332d37; border-bottom: 0; font-weight: bold; padding: 2pt; }
        .trips { table-layout: fixed; font-size: 7.5pt; }
        .trips th, .trips td { border: 0.5pt solid #332d37; padding: 2pt 3pt; vertical-align: middle; overflow-wrap: break-word; }
        .trips th { background: #f3f0f4; text-align: center; }
        .trips .day-start td { border-top-width: 0.9pt; }
        .trips tr { page-break-inside: avoid; }
        .trips .stores { padding: 0; }
        .store-grid { table-layout: fixed; }
        .store-grid td { border-width: 0 0.5pt 0 0; text-align: center; padding: 2pt 1pt; }
        .store-grid td:last-child { border-right: 0; }
        .stock-transfer, .trips .store-type { background: #fff37a; }
        .trips .store-type { font-weight: bold; text-align: center; }
        .center { text-align: center; }
        .number { text-align: right; white-space: nowrap; }
        .rate-total { background: #60385d; color: #fff; font-weight: bold; }
        .trips .rate-total .number { background: #fff37a; color: #18151a; }
        .totals { width: 31%; margin: 6pt 0 0 auto; page-break-inside: avoid; }
        .totals td { border: 0.5pt solid #332d37; padding: 2pt 5pt; }
        .totals .due { background: #fff37a; font-weight: bold; }
    </style>
</head>
<body>
@php
    $isCargoRush = in_array($issuer?->code, ['cargo-rush', 'cargorush', 'cargorush-trucking-services'], true);
    $formatDate = static fn (string $date): string => \Illuminate\Support\Carbon::parse($date)->format('F j, Y');
@endphp
@foreach ($sections as $section)
    @php
        $rows = $section['rows'];
        $first = $rows->first();
        $customer = $first['invoice']->customer;
        $cutoff = $first['cutoff'];
        $billedDates = $rows->pluck('billed_date')->filter()->unique()->sort()->values();
        $invoiceNumbers = $rows->pluck('invoice.number')->unique()->sort(SORT_NATURAL)->values();
        $invoiceNumber = $first['invoice']->billing_number ?? ($invoiceNumbers->first().($invoiceNumbers->count() > 1
            ? ' to '.$invoiceNumbers->last().' ('.$invoiceNumbers->count().' selected)' : ''));
        $money = static fn ($cents) => number_format($cents / 100, 2);
    @endphp
    <section class="section">
        <header class="issuer">
            <p class="issuer-name">{{ $isCargoRush ? 'CargoRush Trucking Services' : $issuer?->name }}</p>
            <p>{{ $issuer?->address ?: '-' }}</p>
            <p><strong>TIN</strong> {{ $issuer?->tin ?: '-' }}</p>
            <h1>{{ $isCargoRush ? 'Billing Invoice - RDC CDO' : 'Billing Invoice' }}</h1>
            @if ($first['pending'])
                <p>Pending billing · For review</p>
            @endif
        </header>
        <table class="meta"><tr>
            <td>
                <p><strong>Customer name</strong> {{ $first['invoice']->counterparty() }}</p>
                <p><strong>Address</strong> {{ $customer?->address ?: '-' }}</p>
                <p><strong>TIN</strong> {{ $customer?->tin ?: '-' }}</p>
            </td>
            <td class="right">
                <p><strong>Date</strong> {{ $billedDates->isEmpty() ? '-' : $formatDate($billedDates->first()) }}{{ $billedDates->count() > 1 ? ' to '.$formatDate($billedDates->last()) : '' }}</p>
                <p><strong>Invoice number</strong> {{ $invoiceNumber }}</p>
                <p><strong>Covered dates</strong> {{ $formatDate($cutoff['start']) }} to {{ $formatDate($cutoff['end']) }}</p>
            </td>
        </tr></table>
        <p class="grid-title">TRIP BILLING</p>
        <table class="trips">
            <thead>
            <tr>
                <th style="width:7%">Date</th><th style="width:7%">Plate no.</th><th style="width:5%">No. of drops</th>
                <th style="width:14%">Destination</th><th style="width:49%">Store description</th>
                <th style="width:4%">Zone</th><th style="width:8%">Rates</th><th style="width:6%">Remarks</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($rows->groupBy('date') as $date => $dayRows)
                @foreach ($dayRows as $row)
                    @php($firstTripOfDay = $loop->first)
                    @foreach (array_chunk($row['stores'] ?: [''], 20) as $stores)
                        <tr @class(['day-start' => $firstTripOfDay && $loop->first, 'stock-transfer' => $row['type'] === 'Stock transfer'])>
                            <td class="center">{{ $firstTripOfDay && $loop->first ? $date : '' }}</td>
                            <td class="center">{{ $loop->first ? $row['plate'] : '' }}</td>
                            <td class="center">{{ $loop->first ? (count($row['stores']) ?: '-') : '' }}</td>
                            <td>{{ $loop->first ? $row['destination'] : 'Stores continued' }}</td>
                            @if ($row['store_description'] !== null)
                                <td class="store-type">{{ $row['store_description'] }}</td>
                            @else
                                <td class="stores">
                                    <table class="store-grid">
                                        <tr>@foreach (array_pad($stores, 20, '') as $store)<td>{{ $store }}</td>@endforeach</tr>
                                    </table>
                                </td>
                            @endif
                            <td class="center">{{ $loop->first ? $row['zone'] : '' }}</td>
                            <td class="number">{{ $loop->first ? $money($row['rate_cents']) : '' }}</td>
                            <td>{{ $loop->first ? $row['size'] : '' }}@if ($loop->first && $row['fuel_paid_by_owner'])<div>KFuel paid by owner</div>@endif</td>
                        </tr>
                    @endforeach
                @endforeach
            @endforeach
            <tr class="rate-total"><td colspan="6">TOTAL RATES BEFORE VAT</td><td class="number">{{ $money($section['subtotal_cents']) }}</td><td></td></tr>
            </tbody>
        </table>
        <table class="totals">
            <tr><td>Subtotal before VAT</td><td class="number">{{ $money($section['subtotal_cents']) }}</td></tr>
            <tr><td>VAT</td><td class="number">{{ $money($section['vat_cents']) }}</td></tr>
            <tr><td>Invoice total</td><td class="number">{{ $money($section['total_cents']) }}</td></tr>
            <tr><td>Less {{ $section['deduction_percent'] }}% of subtotal before VAT</td><td class="number">({{ $money($section['deduction_cents']) }})</td></tr>
            <tr class="due"><td>Amount due</td><td class="number">{{ $money($section['due_cents']) }}</td></tr>
        </table>
    </section>
@endforeach
</body>
</html>
