<table class="freight" aria-label="TRIP BILLING">
    <thead><tr>
        <th style="width:4%">Count</th>
        <th style="width:9%">Trip reference</th>
        <th style="width:7%">Dispatch slip number</th>
        <th style="width:9%">Delivery date</th>
        <th style="width:7%">Truck type / capacity</th>
        <th style="width:6%">Plate #</th>
        <th style="width:8%">Destination</th>
        <th style="width:7%">Quoted rate</th>
        <th style="width:4%">No. of drops</th>
        <th style="width:7%">Extra drop fee</th>
        <th style="width:6%">Demurrage hours</th>
        <th style="width:6%">Fee per hour</th>
        <th style="width:7%">Demurrage fee</th>
        <th style="width:5%">Remarks</th>
        <th style="width:8%">Total before VAT</th>
    </tr></thead>
    <tbody>
    @foreach ($rows as $row)
        <tr>
            <td>{{ $loop->iteration }}</td>
            <td>
                {{ $row['reference'] }}
                @if ($stripping = $row['invoice']->stripping_charge)
                    <br>Stripping<br>{{ $stripping['boxes'] }} {{ $stripping['boxes'] === 1 ? 'box' : 'boxes' }} × {{ $money($stripping['rate_cents']) }}
                    <br>{{ $money($stripping['charge_cents']) }}
                @endif
            </td>
            <td style="word-wrap: break-word">{{ $row['invoice']->trip->deliveryLog?->dispatch_slip_number ?? '-' }}</td>
            <td>{{ $formatDate($row['date']) }}</td>
            <td>@if ($row['truck_type']){{ $row['truck_type'] }}<br>@endif{{ $row['size'] }}</td>
            <td>{{ $row['plate'] }}</td>
            <td>{{ $row['destination'] }}</td>
            <td class="number">{{ $row['invoice']->trip->price_cents === null ? '' : $money($row['invoice']->trip->price_cents) }}</td>
            @php($drops = $row['invoice']->drop_charge)
            <td>{{ $drops['count'] ?? '-' }}</td>
            <td class="number">{{ $money($drops['charge_cents'] ?? 0) }}</td>
            @php($charge = $row['invoice']->demurrage)
            <td class="number">{{ number_format(($charge['minutes'] ?? 0) / 60, 2) }}</td>
            <td class="number">{{ isset($charge['hourly_cents']) ? $money($charge['hourly_cents']) : '-' }}</td>
            <td class="number">{{ ($charge['minutes'] ?? 0) > 0 && !isset($charge['hourly_cents']) ? 'Fee not set' : $money($charge['charge_cents'] ?? 0) }}</td>
            <td class="remarks">{{ $row['remarks'] }}</td>
            <td class="number">{{ $money($row['rate_cents']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
<table class="footer"><tr>
    <td class="signature">Submitted by<div class="signature-line">ALBERTO ATAMOSA - OIC</div></td>
    <td class="signature">Received by<div class="signature-line"></div></td>
    <td>
<table class="totals">
    <tr><td>Freight before VAT</td><td class="number">{{ $money($section['subtotal_cents'] - $section['demurrage_cents'] - $section['drop_cents'] - $section['stripping_cents']) }}</td></tr>
    @if ($section['stripping_boxes'])
        <tr><td>Stripping ({{ $section['stripping_boxes'] }} {{ $section['stripping_boxes'] === 1 ? 'box' : 'boxes' }}) before VAT</td><td class="number">{{ $money($section['stripping_cents']) }}</td></tr>
    @endif
    <tr><td>Extra drops ({{ $section['extra_drops'] }}) before VAT</td><td class="number">{{ $money($section['drop_cents']) }}</td></tr>
    <tr><td>Demurrage ({{ number_format($section['demurrage_minutes'] / 60, 2) }} hours) before VAT</td><td class="number">{{ $money($section['demurrage_cents']) }}</td></tr>
    <tr><td>Subtotal before VAT</td><td class="number">{{ $money($section['subtotal_cents']) }}</td></tr>
    <tr><td>VAT</td><td class="number">{{ $money($section['vat_cents']) }}</td></tr>
    <tr><td>Invoice total</td><td class="number">{{ $money($section['total_cents']) }}</td></tr>
    <tr><td>Less {{ $section['deduction_percent'] }}% of subtotal before VAT</td><td class="number">({{ $money($section['deduction_cents']) }})</td></tr>
    <tr class="due"><td>Amount due</td><td class="number">{{ $money($section['due_cents']) }}</td></tr>
</table>
    </td>
</tr></table>
