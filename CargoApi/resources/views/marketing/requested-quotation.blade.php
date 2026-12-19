<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $reference }}</title>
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
        .estimate-status { color: #15589c; font-weight: bold; }
        .recipient { background: #eff6fc; border-left: 2pt solid #15589c; margin-top: 10pt; padding: 6pt 9pt; }
        .recipient h2 { font-size: 9pt; margin: 0 0 2pt; }
        .charges th, .charges td { padding: 5pt 8pt; text-align: left; vertical-align: top; border-bottom: 0.7pt solid #d8e3ec; }
        .charges thead th { background: #103f70; color: #fff; font-size: 8.5pt; }
        .charges .amount { text-align: right; width: 26%; white-space: nowrap; }
        .charges .line.alt { background: #f4f8fc; }
        .charge-detail { display: block; color: #476079; font-size: 8pt; }
        .charges .subtotal td { border-top: 1pt solid #b8cfe2; font-weight: bold; }
        .charges .total td { background: #dceeff; color: #103f70; font-size: 11pt; font-weight: bold; border-bottom: 1pt solid #15589c; }
        .charges .total { page-break-inside: avoid; }
        .shipment-facts td { background: #f4f8fc; border: 0.7pt solid #d8e3ec; padding: 5pt 8pt; vertical-align: top; }
        .shipment-facts strong { display: block; color: #294860; font-size: 8pt; }
        .route { margin-top: 7pt; }
        .route th, .route td, .stops th, .stops td { padding: 4pt 7pt; border-bottom: 0.7pt solid #d8e3ec; text-align: left; vertical-align: top; }
        .route th { color: #294860; width: 15%; }
        .stops { margin-top: 6pt; }
        .stops thead th { background: #edf5fc; color: #294860; font-size: 8pt; }
        .stops .stop-number { width: 9%; }
        .stops .distance { text-align: right; width: 17%; white-space: nowrap; }
        .map-pin { font-size: 8pt; white-space: nowrap; }
        .route-total { margin: 4pt 0; text-align: right; color: #294860; }
        .route-record { margin-top: 10pt; page-break-inside: avoid; }
        .route-record td { padding: 7pt 9pt; background: #eff6fc; border: .7pt solid #d8e3ec; }
        .route-record strong { color: #103f70; }
        .shipment-note { margin-top: 4pt; }
        .shipment-note strong { color: #294860; }
        @include('pricing.trucking-charge-schedule-styles')
        @if (isset($routeFreightCents) && $currency === 'PHP')
            .additional-rate-amount { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; }
            .additional-rate-amount .estimate-amount { display: block; font-weight: normal; }
        @endif
        .multiline { white-space: pre-line; }
        a { color: #15589c; text-decoration: none; }
        footer { margin-top: 11pt; padding-top: 6pt; border-top: 0.7pt solid #d8e3ec; color: #476079; font-size: 8pt; }
        .credit { font-size: 7.5pt; }
    </style>
</head>
<body>
    @php($money = fn ($cents) => number_format($cents / 100, 2))
    @php($vatInclusive = $pricing['vat_inclusive'] ?? false)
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
                <h1>{{ $title }}</h1>
                @if ($isEstimate)
                    <p class="estimate-status">Estimate</p>
                @endif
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

    @if ($customerName || $customerCompany || $customerEmail || $customerPhone || ! empty($customerContact))
        <div class="recipient">
            <h2>Prepared for</h2>
            <p><strong>{{ $customerName }}</strong>{{ $customerCompany ? ' | '.$customerCompany : '' }}</p>
            @if ($customerEmail || $customerPhone || ! empty($customerContact))
                <p class="recipient-contact">{{ implode(' | ', array_filter([$customerEmail, $customerPhone, $customerContact ?? null])) }}</p>
            @endif
        </div>
    @endif

    @if (! empty($routeRecord))
        <table class="route-record" aria-label="Recorded distance and pricing">
            <tr>
                <td>
                    <strong>Recorded one-way road distance</strong><br>{{ $routeRecord['distance'] }}
                    @if ($routeRecord['source'])<span class="charge-detail">{{ $routeRecord['source'] }}</span>@endif
                </td>
                @if ($routeRecord['basis'])
                    <td>
                        <strong>Pricing basis</strong><br>{{ $routeRecord['basis'] }}
                        @if ($routeRecord['weightPriced'])
                            <span class="charge-detail">Road distance is shown for route reference.</span>
                        @elseif ($routeRecord['perKm'] !== null)
                            <span class="charge-detail">{{ $currency }} {{ $money($routeRecord['perKm']) }} per km</span>
                            @if ($routeRecord['included'])
                                <span class="charge-detail">{{ $routeRecord['included'] }} included at the starting price</span>
                            @endif
                            <span class="charge-detail">{{ $routeRecord['chargeable'] }} billed at the per-kilometer rate</span>
                        @endif
                    </td>
                @endif
            </tr>
        </table>
    @endif

    <h2>Charges</h2>
    <table class="charges">
        <thead><tr><th scope="col">Description</th><th scope="col" class="amount">Amount ({{ $currency }}{{ $vatInclusive ? ', VAT incl.' : '' }})</th></tr></thead>
        <tbody>
            @foreach ($pricing['lines'] as $line)
                <tr class="line{{ $loop->even ? ' alt' : '' }}">
                    <td>
                        {{ $line['label'] }}
                        @if (! empty($line['basis'])) <span class="charge-detail">{{ str_replace('₱', $currency.' ', $line['basis']) }}</span> @endif
                        @if (! empty($line['source'])) <span class="charge-detail">{{ $line['source'] }}</span> @endif
                    </td>
                    <td class="amount">{{ $money($line['cents']) }}</td>
                </tr>
            @endforeach
            <tr class="subtotal"><td>{{ $vatInclusive ? 'Before VAT' : 'Subtotal' }}</td><td class="amount">{{ $money($pricing['subtotal_cents']) }}</td></tr>
            <tr><td>{{ $vatInclusive ? 'Included VAT' : 'VAT' }} @if (! empty($vatSource)) <span class="charge-detail">{{ $vatSource }}</span> @endif</td><td class="amount">{{ $money($pricing['vat_cents']) }}</td></tr>
            <tr class="total"><td>{{ $isEstimate ? 'Estimated total' : 'Total quotation' }}</td><td class="amount">{{ $currency }} {{ $money($pricing['total_cents']) }}</td></tr>
        </tbody>
    </table>
    @if (! empty($rateSource))
        <p class="charge-detail">{{ $rateSource }}</p>
    @endif

    @if ($shipment)
        <h2>Shipment details</h2>
        @if (! empty($shipment['facts']))
            <table class="shipment-facts" role="presentation">
                <colgroup><col width="33.33%"><col width="33.33%"><col width="33.33%"></colgroup>
                @foreach (array_chunk($shipment['facts'], 3, true) as $row)
                    <tr>
                        @foreach ($row as $label => $value)
                            <td><strong>{{ $label }}</strong><span class="multiline">{{ $value }}</span></td>
                        @endforeach
                        @if (count($row) < 3)
                            <td colspan="{{ 3 - count($row) }}"></td>
                        @endif
                    </tr>
                @endforeach
            </table>
        @endif

        @if (! empty($shipment['locations']))
            <table class="route">
                @foreach ($shipment['locations'] as $label => $location)
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        <td>
                            <span class="multiline">{{ $location['address'] }}</span>
                            @if ($location['pin'])
                                <a class="map-pin" href="{{ $location['pin'] }}">View map pin</a>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </table>
        @endif

        @if (! empty($shipment['stops']))
            <table class="stops">
                <thead>
                    <tr>
                        <th scope="col" class="stop-number">Stop</th>
                        <th scope="col">Drop-off location</th>
                        @if (! empty($shipment['hasLegs']))
                            <th scope="col" class="distance">Leg (km)</th>
                            <th scope="col" class="distance">Running total (km)</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($shipment['stops'] as $stop)
                        <tr>
                            <td>{{ $stop['number'] }}</td>
                            <td>
                                <span class="multiline">{{ $stop['address'] }}</span>
                                @if ($stop['pin'])
                                    <a class="map-pin" href="{{ $stop['pin'] }}">View map pin</a>
                                @endif
                            </td>
                            @if (! empty($shipment['hasLegs']))
                                <td class="distance">{{ $stop['leg'] ?? '-' }}</td>
                                <td class="distance">{{ $stop['running'] ?? '-' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @if (empty($routeRecord) && ! empty($shipment['distance']))
            <p class="route-total"><strong>Total road distance</strong> {{ $shipment['distance'] }}</p>
        @endif
        @if (! empty($shipment['stopNotes']))
            <p class="shipment-note multiline"><strong>Drop-off details</strong><br>{{ $shipment['stopNotes'] }}</p>
        @elseif (! empty($shipment['multipleStops']))
            <p class="shipment-note">Multiple delivery stops requested.</p>
        @endif
        @if (! empty($shipment['vehicleAccess']))
            <p class="shipment-note"><strong>Vehicle access</strong> <span class="multiline">{{ $shipment['vehicleAccess'] }}</span></p>
        @endif
        @if (! empty($shipment['notes']))
            <p class="shipment-note"><strong>Shipment notes</strong> <span class="multiline">{{ $shipment['notes'] }}</span></p>
        @endif
    @endif

    @if ($isEstimate)
        <h2>Quotation terms</h2>
        @include('pricing.estimate-terms')
    @elseif ($pricing['terms'])
        <h2>Quotation terms</h2>
        <p class="multiline">{{ $pricing['terms'] }}</p>
    @endif

    @include('pricing.trucking-charge-schedule')

    @if (! empty($resolution))
        <h2>Resolution draft</h2>
        <p class="multiline">{{ $resolution }}</p>
    @endif

    <footer>
        <p>Include the quotation reference when arranging your shipment. Changes to shipment details may require a revised quotation.</p>
        @if (is_string($routingCredit) && str_contains($routingCredit, 'Geoapify'))
            <p class="credit">Routing powered by <a href="https://www.geoapify.com/">Geoapify</a> | <a href="https://www.openstreetmap.org/copyright">&copy; OpenStreetMap contributors</a></p>
        @endif
    </footer>
</body>
</html>
