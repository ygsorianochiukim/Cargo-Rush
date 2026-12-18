<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Quotation {{ $quote->reference }}</title>
    <style>
        @page { margin: 32pt 44pt; }
        body { color: #172538; font: 10pt DejaVu Sans, sans-serif; line-height: 1.38; }
        header { border-top: 5pt solid #ba1c2d; border-bottom: 1pt solid #ccd6e1; padding: 10pt 0; }
        h1 { color: #153b67; font-size: 24pt; margin: 3pt 0; }
        h2 { color: #153b67; font-size: 13pt; margin: 12pt 0 5pt; page-break-after: avoid; }
        p { margin: 3pt 0; word-wrap: break-word; }
        .quiet { color: #486078; }
        .details { margin: 0 0 3pt; }
        .details strong { color: #3b536b; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; }
        th, td { padding: 4pt 8pt; border-bottom: 1pt solid #dbe3ec; text-align: left; vertical-align: top; }
        th { color: #3b536b; }
        td { word-wrap: break-word; }
        .amount { text-align: right; width: 29%; }
        .total td { background: #153b67; color: white; font-size: 12pt; font-weight: bold; }
        .multiline { white-space: pre-line; }
        footer { margin-top: 14pt; color: #486078; font-size: 9pt; }
    </style>
</head>
<body>
    @php($money = fn ($cents) => 'PHP '.number_format($cents / 100, 2))
    <header>
        <strong>CARGORUSH LOGISTICS, INC.</strong>
        <h1>Freight quotation</h1>
        <p class="quiet">{{ $quote->reference }} &nbsp; | &nbsp; Revision {{ $quote->quote_revision }}</p>
        <p class="quiet">Prepared {{ $prepared }} (Philippine time){{ $pricing['valid_until'] ? ' | Valid until '.$pricing['valid_until'] : '' }}</p>
    </header>

    <h2>Prepared for</h2>
    <p>{{ $quote->contact_name }}{{ $customerCompany ? ' / '.$customerCompany : '' }}</p>
    <p class="quiet">{{ implode('  |  ', array_filter([$quote->email, $quote->phone])) }}</p>

    <h2>Price breakdown</h2>
    <table>
        <thead><tr><th scope="col">Charge</th><th scope="col" class="amount">Amount</th></tr></thead>
        <tbody>
            @foreach ($pricing['lines'] as $line)
                <tr><td>{{ $line['label'] }}</td><td class="amount">{{ $money($line['cents']) }}</td></tr>
            @endforeach
            <tr><td>Subtotal</td><td class="amount">{{ $money($pricing['subtotal_cents']) }}</td></tr>
            <tr><td>VAT</td><td class="amount">{{ $money($pricing['vat_cents']) }}</td></tr>
            <tr class="total"><td>Total quotation</td><td class="amount">{{ $money($pricing['total_cents']) }}</td></tr>
        </tbody>
    </table>

    @if ($fields)
        <h2>Shipment details</h2>
        @foreach ($fields as $label => $value)
            @if (filled($value))
                <p class="details"><strong>{{ $label }}</strong> <span class="multiline">{{ $value }}</span></p>
            @endif
        @endforeach
    @endif

    @if ($pricing['terms'])
        <h2>Quotation terms</h2>
        <p class="multiline">{{ $pricing['terms'] }}</p>
    @endif

    <footer><p>Please include the quotation reference when arranging your shipment. Changes to the shipment may require a revised quotation.</p></footer>
</body>
</html>
