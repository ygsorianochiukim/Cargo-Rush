<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Quotation {{ $reference }}</title>
    <style>
        @page { margin: 44pt; }
        body { color: #172538; font: 10pt DejaVu Sans, sans-serif; line-height: 1.45; }
        header { border-top: 5pt solid #ba1c2d; border-bottom: 1pt solid #ccd6e1; padding: 16pt 0; }
        h1 { color: #153b67; font-size: 26pt; margin: 5pt 0 2pt; }
        h2 { color: #153b67; font-size: 13pt; margin: 18pt 0 5pt; }
        p { margin: 4pt 0; }
        .quiet { color: #486078; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; }
        th, td { padding: 6pt 8pt; border-bottom: 1pt solid #dbe3ec; text-align: left; vertical-align: top; }
        th { width: 28%; color: #3b536b; }
        td { word-wrap: break-word; }
        .amount { text-align: right; }
        .total th, .total td { background: #153b67; color: white; font-size: 12pt; font-weight: bold; }
        footer { margin-top: 16pt; }
        footer p { font-size: 9pt; }
    </style>
</head>
<body>
    @php
        $money = fn (int $cents) => $option['currency'].' '.number_format($cents / 100, 2);
        $pin = fn (array $point) => number_format((float) $point['lat'], 5, '.', '').', '.number_format((float) $point['lng'], 5, '.', '');
    @endphp
    <header>
        <strong>CARGORUSH LOGISTICS, INC.</strong>
        <h1>Freight quotation</h1>
        <p class="quiet">{{ $reference }} &nbsp; | &nbsp; Issued {{ $issued }} (Philippine time)</p>
    </header>
    <h2>Prepared for</h2>
    <p>{{ $shipment['name'] }}{{ empty($shipment['company']) ? '' : ' / '.$shipment['company'] }}</p>
    <p class="quiet">{{ $shipment['email'] }} &nbsp; | &nbsp; {{ $shipment['phone'] }}</p>

    <h2>Shipment</h2>
    <table>
        <tr><th scope="row">Service</th><td>{{ $shipment['service'] }}</td></tr>
        <tr><th scope="row">Truck</th><td>{{ $option['label'] }} ({{ $option['capacity_cbm'] }} m³)</td></tr>
        <tr><th scope="row">Pickup</th><td>{{ $shipment['pickup'] ?? '' }}<br>{{ $pin($shipment['origin']) }}</td></tr>
        <tr><th scope="row">Delivery</th><td>{{ $shipment['dropoff'] ?? '' }}<br>{{ $pin($shipment['destination']) }}</td></tr>
        <tr><th scope="row">Road distance</th><td>{{ $distance }} km &nbsp; | &nbsp; One delivery stop</td></tr>
        <tr><th scope="row">Cargo</th><td>{{ $shipment['cargo'] }}<br>{{ number_format($shipment['weight_kg']) }} kg &nbsp; | &nbsp; {{ $shipment['volume_cbm'] }} m³</td></tr>
        @if (! empty($shipment['date']))
            <tr><th scope="row">Preferred pickup</th><td>{{ $shipment['date'] }}</td></tr>
        @endif
    </table>

    <h2>Price</h2>
    <table>
        <tr><th scope="row">Freight rate</th><td class="amount">{{ $money($option['freight_cents']) }}</td></tr>
        <tr><th scope="row">Fuel adjustment</th><td class="amount">{{ $money($option['fuel_cents']) }}</td></tr>
        <tr><th scope="row">Before VAT</th><td class="amount">{{ $money($option['net_cents']) }}</td></tr>
        <tr><th scope="row">VAT</th><td class="amount">{{ $money($option['vat_cents']) }}</td></tr>
        <tr class="total"><th scope="row">Total</th><td class="amount">{{ $money($option['total_cents']) }}</td></tr>
    </table>
    <footer>
        @if ($option['vat_cents'] > 0 && $option['freight_cents'] + $option['fuel_cents'] === $option['total_cents'])
            <p>The freight rate and fuel adjustment already include VAT.</p>
        @endif
        <p>Pricing applies to the route pins and cargo details shown above. Changes to the shipment may require a revised quotation.</p>
        <p>Use the quotation reference to arrange your shipment. Truck availability and pickup date are confirmed separately.</p>
    </footer>
</body>
</html>
