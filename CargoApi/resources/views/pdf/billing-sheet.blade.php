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
        .meta .recipient td { width: auto; padding: 0; vertical-align: top; }
        .meta .recipient .bill-label { width: 33pt; }
        .meta .right { width: 32%; }
        @include('pdf.trip-grid-styles')
        .totals { width: 31%; margin: 6pt 0 0 auto; page-break-inside: avoid; }
        .totals td { border: 0.5pt solid #332d37; padding: 2pt 5pt; }
        .totals .due { background: #fff37a; font-weight: bold; }
        .freight { table-layout: fixed; font-size: 8pt; }
        .freight th, .freight td { border: 0.6pt solid #444; padding: 5pt 4pt; text-align: center; overflow-wrap: break-word; }
        .freight th { background: #f0f0ee; font-size: 7pt; text-transform: uppercase; }
        .freight tr, .footer { page-break-inside: avoid; }
        .freight .remarks { text-align: left; }
        .freight .number { text-align: right; white-space: nowrap; }
        .footer { margin-top: 7pt; }
        .signature { width: 32%; padding-right: 4%; vertical-align: top; }
        .signature-line { width: 85%; margin-top: 10pt; height: 14pt; line-height: 9pt; border-bottom: 0.6pt solid #444; text-align: center; font-weight: bold; }
        .footer .totals { width: 100%; margin: 0; }
        .footer .totals td { border: 0; padding: 2pt 4pt; }
        .footer .totals .due { background: transparent; font-weight: bold; border-top: 0.8pt solid #444; }
        .footer .due .number { background: #ffe66a; }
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
            @unless ($customer?->isSafeexpress())
                <h1>{{ $isCargoRush ? 'Billing Invoice - RDC CDO' : 'Billing Invoice' }}</h1>
                @if ($first['pending'])
                    <p>Pending billing · For review</p>
                @endif
            @endunless
        </header>
        <table class="meta"><tr>
            <td>
                @if ($customer?->isSafeexpress())
                    @php
                        $recipientLines = preg_split('/\s+(?=SYSU ACCOUNT OPERATION\s*$)/i', trim($customer->address ?: $first['invoice']->counterparty()), 2);
                    @endphp
                    <table class="recipient"><tr>
                        <td class="bill-label"><strong>Bill To:</strong></td>
                        <td>{{ $recipientLines[0] }}@isset($recipientLines[1])<br>{{ $recipientLines[1] }}@endisset</td>
                    </tr></table>
                @else
                    <p><strong>Customer name</strong> {{ $first['invoice']->counterparty() }}</p>
                    <p><strong>Address</strong> {{ $customer?->address ?: '-' }}</p>
                @endif
                <p><strong>TIN</strong> {{ $customer?->tin ?: '-' }}</p>
            </td>
            <td class="right">
                <p><strong>Date</strong> {{ $billedDates->isEmpty() ? '-' : $formatDate($billedDates->first()) }}{{ $billedDates->count() > 1 ? ' to '.$formatDate($billedDates->last()) : '' }}</p>
                <p><strong>Invoice number</strong> {{ $invoiceNumber }}</p>
                <p><strong>Covered dates</strong> {{ $formatDate($cutoff['start']) }} to {{ $formatDate($cutoff['end']) }}</p>
            </td>
        </tr></table>
        @if ($customer?->isSafeexpress())
            @include('pdf.safeexpress-freight')
        @else
            @include('pdf.trip-grid', ['rental' => false])
            <table class="totals">
                <tr><td>Subtotal before VAT</td><td class="number">{{ $money($section['subtotal_cents']) }}</td></tr>
                <tr><td>VAT</td><td class="number">{{ $money($section['vat_cents']) }}</td></tr>
                <tr><td>Invoice total</td><td class="number">{{ $money($section['total_cents']) }}</td></tr>
                <tr><td>Less {{ $section['deduction_percent'] }}% of subtotal before VAT</td><td class="number">({{ $money($section['deduction_cents']) }})</td></tr>
                <tr class="due"><td>Amount due</td><td class="number">{{ $money($section['due_cents']) }}</td></tr>
            </table>
        @endif
    </section>
@endforeach
</body>
</html>
