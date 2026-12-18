<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Quotation {{ $reference }}</title>
    <style>
        @page { margin: 30pt 40pt; }
        body { color: #172a3c; font: 9.5pt DejaVu Sans, sans-serif; line-height: 1.4; }
        p { margin: 2pt 0; word-wrap: break-word; }
        h1 { color: #103f70; font-size: 21pt; line-height: 1.12; margin: 0 0 7pt; }
        h2 { color: #103f70; font-size: 12pt; margin: 13pt 0 5pt; page-break-after: avoid; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; }
        td, th { word-wrap: break-word; }
        .masthead { border-bottom: 2pt solid #15589c; }
        .masthead td { vertical-align: top; padding: 0 0 11pt; }
        .masthead .issuer { width: 55%; padding-right: 15pt; }
        .logo { height: 35pt; max-width: 214pt; margin-bottom: 5pt; }
        .company { color: #103f70; font-size: 10pt; }
        .company-contact, .meta, .recipient-contact { color: #476079; font-size: 8.5pt; }
        .meta p { margin: 1pt 0; }
        .meta strong { color: #294860; }
        .recipient { background: #eff6fc; border-left: 2pt solid #15589c; margin-top: 10pt; padding: 6pt 9pt; }
        .recipient h2 { font-size: 9pt; margin: 0 0 2pt; }
        .charges th, .charges td { padding: 5pt 8pt; text-align: left; vertical-align: top; border-bottom: 0.7pt solid #d8e3ec; }
        .charges thead th { background: #103f70; color: #fff; font-size: 8.5pt; }
        .charges .amount { text-align: right; width: 26%; white-space: nowrap; }
        .charges .line.alt { background: #f4f8fc; }
        .charges .subtotal td { border-top: 1pt solid #b8cfe2; font-weight: bold; }
        .charges .total td { background: #dceeff; color: #103f70; font-size: 11pt; font-weight: bold; border-bottom: 1pt solid #15589c; }
        .charges .total { page-break-inside: avoid; }
        .detail { margin: 0 0 3pt; }
        .detail strong { color: #294860; }
        .multiline { white-space: pre-line; }
        a { color: #15589c; text-decoration: none; }
        footer { margin-top: 11pt; padding-top: 6pt; border-top: 0.7pt solid #d8e3ec; color: #476079; font-size: 8pt; }
        .credit { font-size: 7.5pt; }
    </style>
</head>
<body>
    @php($money = fn ($cents) => number_format($cents / 100, 2))
    <table class="masthead" role="presentation">
        <tr>
            <td class="issuer">
                @if ($logo)
                    <img class="logo" src="{{ $logo }}" alt="{{ $companyName }} logo">
                @endif
                <p class="company"><strong>{{ $companyName }}</strong></p>
                @if ($companyAddress)
                    <p class="company-contact">{{ $companyAddress }}</p>
                @endif
                @if ($companyTin)
                    <p class="company-contact">TIN {{ $companyTin }}</p>
                @endif
                @if ($companyEmail || $companyPhone)
                    <p class="company-contact">{{ implode(' | ', array_filter([$companyEmail, $companyPhone])) }}</p>
                @endif
            </td>
            <td class="meta">
                <h1>Freight quotation</h1>
                <p><strong>Reference</strong> {{ $reference }}</p>
                <p><strong>Prepared</strong> {{ $prepared }} (PH time)</p>
                @if ($revision)
                    <p><strong>Revision</strong> {{ $revision }}</p>
                @endif
                @if ($pricing['valid_until'])
                    <p><strong>Valid until</strong> {{ $pricing['valid_until'] }}</p>
                @endif
            </td>
        </tr>
    </table>

    <div class="recipient">
        <h2>Prepared for</h2>
        <p><strong>{{ $customerName }}</strong>{{ $customerCompany ? ' | '.$customerCompany : '' }}</p>
        @if ($customerEmail || $customerPhone)
            <p class="recipient-contact">{{ implode(' | ', array_filter([$customerEmail, $customerPhone])) }}</p>
        @endif
    </div>

    <h2>Charges</h2>
    <table class="charges">
        <thead><tr><th scope="col">Description</th><th scope="col" class="amount">Amount ({{ $currency }})</th></tr></thead>
        <tbody>
            @foreach ($pricing['lines'] as $line)
                <tr class="line{{ $loop->even ? ' alt' : '' }}"><td>{{ $line['label'] }}</td><td class="amount">{{ $money($line['cents']) }}</td></tr>
            @endforeach
            <tr class="subtotal"><td>Subtotal</td><td class="amount">{{ $money($pricing['subtotal_cents']) }}</td></tr>
            <tr><td>VAT</td><td class="amount">{{ $money($pricing['vat_cents']) }}</td></tr>
            <tr class="total"><td>Total quotation</td><td class="amount">{{ $currency }} {{ $money($pricing['total_cents']) }}</td></tr>
        </tbody>
    </table>

    @if ($fields)
        <h2>Shipment details</h2>
        @foreach ($fields as $label => $value)
            @if (filled($value))
                <p class="detail"><strong>{{ $label }}</strong> <span class="multiline">{{ $value }}</span></p>
            @endif
        @endforeach
    @endif

    @if ($pricing['terms'])
        <h2>Quotation terms</h2>
        <p class="multiline">{{ $pricing['terms'] }}</p>
    @endif

    <footer>
        <p>Include the quotation reference when arranging your shipment. Changes to shipment details may require a revised quotation.</p>
        @if (is_string($routingCredit) && str_contains($routingCredit, 'Geoapify'))
            <p class="credit">Routing powered by <a href="https://www.geoapify.com/">Geoapify</a> | <a href="https://www.openstreetmap.org/copyright">&copy; OpenStreetMap contributors</a></p>
        @endif
    </footer>
</body>
</html>
