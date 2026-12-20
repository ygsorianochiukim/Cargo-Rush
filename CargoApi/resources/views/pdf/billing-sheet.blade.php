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
        @include('pdf.trip-grid-styles')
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
        @include('pdf.trip-grid', ['rental' => false])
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
