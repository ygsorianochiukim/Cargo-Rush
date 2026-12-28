<table class="freight" aria-label="TRIP BILLING">
    <thead><tr>
        <th style="width:3%">Count</th>
        <th style="width:8%">Trip reference</th>
        <th style="width:7%">Dispatch slip number</th>
        <th style="width:8%">Delivery date</th>
        <th style="width:7%">Truck type / capacity</th>
        <th style="width:6%">Plate #</th>
        <th style="width:9%">Destination</th>
        <th style="width:7%">Quoted rate</th>
        <th style="width:3%">Total drops</th>
        <th style="width:4%">Charged drops</th>
        <th style="width:5%">Drop fee</th>
        <th style="width:5%">Demurrage hours</th>
        <th style="width:6%">Fee per hour</th>
        <th style="width:7%">Demurrage fee</th>
        <th style="width:7%">Remarks</th>
        <th style="width:8%">Total before VAT</th>
    </tr></thead>
    <tbody>
    @foreach ($rows as $row)
        <tr>
            <td>{{ $loop->iteration }}</td>
            <td>{{ $row['reference'] }}</td>
            <td style="word-wrap: break-word">{{ $row['invoice']->trip->deliveryLog?->dispatch_slip_number ?? '-' }}</td>
            <td>{{ $formatDate($row['date']) }}</td>
            <td>@if ($row['truck_type']){{ $row['truck_type'] }}<br>@endif{{ $row['size'] }}</td>
            <td>{{ $row['plate'] }}</td>
            <td>{{ $row['destination'] }}</td>
            <td class="number">{{ $row['invoice']->trip->price_cents === null ? '' : $money($row['invoice']->trip->price_cents) }}</td>
            <td>{{ $row['invoice']->drop_charge['count'] ?? '-' }}</td>
            <td>{{ $row['invoice']->drop_charge['charged'] ?? 0 }}</td>
            <td class="number">{{ $money($row['invoice']->drop_charge['charge_cents'] ?? 0) }}</td>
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
    <td class="signature">Submitted by<div class="signature-line"></div>ALBERTO ATAMOSA - OIC</td>
    <td class="signature">Received by<div class="signature-line"></div></td>
    <td>
<table class="totals">
    <tr><td>Freight before VAT</td><td class="number">{{ $money($section['subtotal_cents'] - $section['demurrage_cents'] - $section['drop_cents']) }}</td></tr>
    <tr><td>Drop fee ({{ $section['total_drops'] }} total drops, {{ $section['charged_drops'] }} charged drops) before VAT</td><td class="number">{{ $money($section['drop_cents']) }}</td></tr>
    <tr><td>Demurrage ({{ number_format($section['demurrage_minutes'] / 60, 2) }} hours) before VAT</td><td class="number">{{ $money($section['demurrage_cents']) }}</td></tr>
    <tr><td>Subtotal before VAT</td><td class="number">{{ $money($section['subtotal_cents']) }}</td></tr>
    <tr><td>VAT</td><td class="number">{{ $money($section['vat_cents']) }}</td></tr>
    <tr><td>Invoice total</td><td class="number">{{ $money($section['total_cents']) }}</td></tr>
    <tr><td>Less {{ $section['deduction_percent'] }}% of subtotal before VAT</td><td class="number">({{ $money($section['deduction_cents']) }})</td></tr>
    <tr class="due"><td>Amount due</td><td class="number">{{ $money($section['due_cents']) }}</td></tr>
</table>
    </td>
</tr></table>
