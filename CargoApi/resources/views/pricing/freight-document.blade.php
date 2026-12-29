<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 34pt 38pt; }
        body { color: #172a3c; font: 9.5pt DejaVu Sans, sans-serif; line-height: 1.4; }
        p { margin: 2pt 0; word-wrap: break-word; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { text-align: left; vertical-align: top; word-wrap: break-word; }
        .header td { padding-bottom: 12pt; }
        .logo { max-width: 215pt; max-height: 39pt; margin-bottom: 5pt; }
        .company { color: #103f70; font-weight: bold; font-size: 11pt; }
        .contact, .detail { color: #4b6073; font-size: 8.5pt; }
        .date { text-align: right; }
        .title { background: #103f70; color: white; border-left: 4pt solid #a11807; padding: 12pt 14pt; margin: 0 0 14pt; }
        h1 { font-size: 19pt; margin: 0; }
        h2 { color: #103f70; font-size: 11pt; margin: 14pt 0 5pt; page-break-after: avoid; }
        thead { display: table-header-group; }
        .rates th, .rates td { padding: 6pt 7pt; border-bottom: .6pt solid #dce4eb; }
        .rates thead th { color: white; background: #15589c; font-size: 8.5pt; }
        tbody tr:nth-child(even) { background: #f3f8fd; }
        .rates tr { page-break-inside: avoid; }
        .band-rates { font-size: 8.5pt; }
        .band-rates th, .band-rates td { padding: 4.5pt 5pt; }
        .number { text-align: right; }
        .total { background: #dff0ff; color: #103f70; font-weight: bold; }
        .summary { background: #eff6fc; padding: 8pt 10pt; margin-bottom: 10pt; }
        @include('pricing.trucking-charge-schedule-styles')
        @isset($truckRates)
            .truck-rates th, .truck-rates td { padding: 7pt 5pt; vertical-align: middle; }
            .truck-rates td.number, .additional-rate-amount { font-family: "DejaVu Sans", sans-serif; font-size: 8.5pt; }
        @endisset
        footer { color: #4b6073; border-top: .6pt solid #dce4eb; margin-top: 14pt; padding-top: 7pt; font-size: 8.5pt; }
    </style>
</head>
<body>
    @php($prefix = isset($truckRates) && $currency === 'PHP' ? '₱' : $currency.' ')
    @php($money = fn (int $cents) => $prefix.number_format($cents / 100, 2))
    @php($quantity = fn (int $milli) => rtrim(rtrim(number_format($milli / 1000, 3), '0'), '.'))
    <table class="header" role="presentation"><tr>
        <td>
            @if ($logo)<img src="{{ $logo }}" class="logo" alt="{{ $company }} logo">@endif
            <p class="company">{{ $company }}</p>
            @if ($address)<p class="contact">{{ $address }}</p>@endif
            @if ($phone || $email)<p class="contact">{{ implode(' · ', array_filter([$phone, $email])) }}</p>@endif
        </td>
        <td class="date" style="width: 32%">
            <p><strong>{{ $document }}</strong></p>
            <p class="contact">{{ $date }}</p>
            @isset($quote)<p class="contact">{{ $quote['reference'] }}</p>@endisset
        </td>
    </tr></table>
    <div class="title"><h1>{{ $title }}</h1></div>

    @isset($quote)
        @php($rate = $quote['rate'])
        @php($unit = $rate->service->unit())
        <div class="summary">
            @if ($quote['customer'])<p><strong>Prepared for</strong> {{ $quote['customer'] }}</p>@endif
            <p><strong>Service</strong> {{ $rate->service->label() }}</p>
            <p><strong>Route</strong> {{ $rate->origin }} to {{ $rate->destination }}</p>
            <p><strong>Chargeable quantity</strong> {{ $quantity($quote['quantity']) }} {{ $unit }}</p>
            @if ($rate->lead_time)<p><strong>Estimated transit</strong> {{ $rate->lead_time }}</p>@endif
        </div>
        <table class="rates">
            <thead><tr><th scope="col">Charge</th><th scope="col" class="number" style="width: 28%">Amount</th></tr></thead>
            <tbody>
                <tr><td>First {{ $quantity($rate->included_milli) }} {{ $unit }}</td><td class="number">{{ $money($rate->base_cents) }}</td></tr>
                @if ($quote['excess'] > 0)
                    <tr><td>Additional {{ $quantity($quote['excess']) }} {{ $unit }} at {{ $money($quote['excessUnitCents']) }} per {{ $unit }}</td><td class="number">{{ $money($quote['excessCents']) }}</td></tr>
                @endif
                @if ($quote['vat'] > 0)
                    <tr><td>Subtotal before VAT</td><td class="number">{{ $money($quote['net']) }}</td></tr>
                    <tr><td>VAT</td><td class="number">{{ $money($quote['vat']) }}</td></tr>
                @endif
                <tr class="total"><th scope="row">Estimated total</th><td class="number">{{ $money($quote['total']) }}</td></tr>
            </tbody>
        </table>
    @elseif (isset($namedRates) || isset($cdiBands))
        @isset($cdiBands)
            @include('pricing.cdi-band-rates')
        @endisset
        @isset($namedRates)
        <table class="rates">
            <thead><tr><th scope="col">Rate name</th><th scope="col">Notes</th><th scope="col" class="number">Amount</th></tr></thead>
            <tbody>
            @forelse ($namedRates as $rate)
                <tr><th scope="row">{{ $rate->label }}</th><td>{{ $rate->notes }}</td><td class="number">{{ $money($rate->amount_cents) }}</td></tr>
            @empty
                <tr><td colspan="3">No rates recorded for this card.</td></tr>
            @endforelse
            </tbody>
        </table>
        @endisset
    @elseif (isset($truckRates))
        @if ($truckRates->isNotEmpty())
            <div class="summary">
                <p>When both weight and distance prices are listed, both apply.</p>
                <p>We charge per km beyond the included distance, or from the first km if no distance is included.</p>
                <p>Estimates may change during the trip. We bill waiting time, demurrage and other applicable fees separately.</p>
            </div>
            <table class="rates truck-rates">
                <thead><tr>
                    <th scope="col" style="width: 18%">Vehicle</th>
                    <th scope="col" style="width: 13%">Truck size</th>
                    <th scope="col" class="number" style="width: 23%">Included weight</th>
                    <th scope="col" class="number" style="width: 12%">Per extra kg</th>
                    <th scope="col" class="number" style="width: 22%">Included distance</th>
                    <th scope="col" class="number" style="width: 12%">Per km</th>
                </tr></thead>
                <tbody>
                    @foreach ($truckRates as $rate)
                        @php($weight = $rate['weight'])
                        @php($distance = $rate['distance'])
                        @php($distanceTier = $distance['tier'] ?? null)
                        <tr>
                            <th scope="row">{{ $rate['name'] }}</th>
                            <td>{{ $rate['cbm'] ? $rate['cbm'].' CBM' : '-' }}</td>
                            <td class="number">
                                @if ($weight)
                                    {{ $quantity($weight['included_grams']) }} kg · <strong>{{ $money($weight['base_cents']) }}</strong>
                                @else - @endif
                            </td>
                            <td class="number">{{ $weight ? $money($weight['per_kg_cents']) : '-' }}</td>
                            <td class="number">
                                @if ($distanceTier)
                                    {{ $quantity($distanceTier['included_metres']) }} km · <strong>{{ $money($distanceTier['base_cents']) }}</strong>
                                @else - @endif
                            </td>
                            <td class="number">{{ $distance ? $money($distance['per_km_cents']) : '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p>Request a trucking quote with your pickup and drop-off locations and cargo weight.</p>
        @endif
    @else
        @forelse ($sections as $section)
            @php($unit = $section['service']->unit())
            <h2>{{ $section['service']->label() }}</h2>
            <table class="rates">
                <thead><tr>
                    <th scope="col" style="width: 21%">Origin</th>
                    <th scope="col" style="width: 21%">Destination</th>
                    <th scope="col" style="width: 24%">Starting price</th>
                    <th scope="col" style="width: 18%">Per extra {{ $unit }}</th>
                    <th scope="col" style="width: 16%">Transit</th>
                </tr></thead>
                <tbody>@foreach ($section['rates'] as $rate)
                    <tr>
                        <td>{{ $rate->origin }}</td>
                        <td>{{ $rate->destination }}</td>
                        @if ($rate->base_cents !== null)
                            <td><strong>{{ $money($rate->base_cents) }}</strong><br><span class="detail">First {{ $quantity($rate->included_milli) }} {{ $unit }}</span></td>
                            <td>
                                {{ $money($rate->excess_cents) }}
                                @if ($rate->bulk_excess_cents !== null)
                                    <br><span class="detail">{{ $money($rate->bulk_excess_cents) }}/kg at 1 t+</span>
                                @endif
                            </td>
                        @else
                            <td colspan="2">Request a quote</td>
                        @endif
                        <td>{{ $rate->lead_time ?? 'On request' }}</td>
                    </tr>
                @endforeach</tbody>
            </table>
        @empty
            <p>Request a quote for your route. Share the pickup and delivery locations, cargo details, and preferred date.</p>
        @endforelse
    @endisset

    @isset($additionalCharges)
        @include('pricing.trucking-charge-schedule')
        @if (isset($truckingVatRateBp))
            <p class="additional-rate-note">VAT rate on applicable freight charges is {{ rtrim(rtrim(number_format($truckingVatRateBp / 100, 2), '0'), '.') }}%.</p>
        @endif
    @endisset

    <footer>
        @if ($vatNote)<p>{{ $vatNote }}</p>@endif
        @isset($quote)
            @include('pricing.estimate-terms')
        @else
            <p>Confirm route availability, timing and any applicable handling or delivery charges before booking.</p>
        @endisset
        @if ($website)<p>{{ $website }}</p>@endif
    </footer>
</body>
</html>
