<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Owner statement of account</title>
    <style>
        @page { margin: 12mm; }
        body { font: 9pt 'DejaVu Sans', sans-serif; color: #161616; }
        header { text-align: center; margin-bottom: 12pt; }
        header img { max-height: 65pt; max-width: 300pt; }
        h1 { font-size: 14pt; margin: 4pt 0 0; }
        .company { font-size: 15pt; font-weight: bold; }
        .meta { width: 100%; margin-bottom: 9pt; }
        .meta td { width: 50%; vertical-align: top; }
        .right { text-align: right; }
        .grid { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 8pt; }
        .grid th, .grid td { border: 0.6pt solid #4c5158; padding: 4pt; overflow-wrap: break-word; vertical-align: top; }
        .grid th { background-color: #eef1f6; }
        .grid tr { page-break-inside: avoid; }
        .total { font-weight: bold; background: #eef1f6; }
        .num { text-align: right; white-space: nowrap; }
        .detail { color: #4c5158; font-size: 7pt; }
        h2 { margin: 12pt 0 3pt; font-size: 10pt; page-break-after: avoid; }
        .fuel-note { margin: 0 0 5pt; font-size: 8pt; page-break-after: avoid; }
        .summary { margin: 11pt 0 0 auto; border-collapse: collapse; width: 34%; page-break-inside: avoid; }
        .summary td { padding: 4pt 7pt; border: 0.6pt solid #4c5158; }
        .signatures { margin-top: 25pt; width: 100%; table-layout: fixed; text-align: center; page-break-inside: avoid; }
        .signatures td { width: 25%; }
        .line { display: block; margin: 20pt 24pt 2pt; border-bottom: 0.6pt solid #4c5158; }
    </style>
</head>
<body>
@php($money = static fn (int $cents): string => number_format($cents / 100, 2))
<header>
    @if ($logo)<img src="{{ $logo }}" alt="{{ $company?->name }}">
    @else <div class="company">{{ $company?->name ?? 'Cargo Rush Trucking Services' }}</div>
    @endif
    <h1>Statement of Account</h1>
</header>
<table class="meta"><tr>
    <td>
        <div><strong>Truck owner</strong> {{ $owner['name'] }}</div>
        @if ($owner['business_name'])<div>{{ $owner['business_name'] }}</div>@endif
        <div><strong>Truck plate</strong> {{ implode(', ', $owner['plates']) }}</div>
        <div><strong>Billing period</strong> {{ $cutoff['label'] }}</div>
    </td>
    <td class="right"><strong>Scheduled billing date</strong> {{ $cutoff['due_on'] }}<br>Currency PHP</td>
</tr></table>
<table class="grid">
    <thead><tr>
        <th scope="col" style="width:7%">Date</th><th scope="col" style="width:5%">Plate #</th><th scope="col" style="width:12%">Destination</th><th scope="col" style="width:3%">Zone</th>
        <th scope="col" style="width:7%">Amount</th><th scope="col" style="width:8%">Driver</th><th scope="col" style="width:6%">Driver rate</th>
        <th scope="col" style="width:8%">Helper 1</th><th scope="col" style="width:8%">Helper 2</th><th scope="col" style="width:6%">Helper rate (total)</th>
        <th scope="col" style="width:5%">Fuel</th><th scope="col" style="width:5%">Allowance</th><th scope="col" style="width:6%">Total wages</th><th scope="col" style="width:7%">Admin fee (%)</th><th scope="col" style="width:7%">Net amount</th>
    </tr></thead>
    <tbody>
    @forelse ($rows as $row)
        <tr>
            <td>{{ $row['on'] }}</td><td>{{ $row['plate'] }}</td>
            <td>
                {{ $row['destination'] }}
                @if (($row['trip_type'] ?? null) === 'special')<div class="detail">Special trip</div>@endif
                @if (($row['trip_type'] ?? null) === 'stock_transfer')<div class="detail">Stock transfer</div>@endif
            </td>
            <td>{{ $row['zone'] }}</td>
            <td class="num">{{ $money($row['gross_cents']) }}</td><td>{{ $row['driver'] }}</td><td class="num">{{ $money($row['driver_salary_cents']) }}</td>
            <td>{{ $row['helpers'][0] ?? '' }}</td>
            <td>
                {{ $row['helpers'][1] ?? '' }}
                @if (count($row['helpers']) > 2)<div class="detail">Also {{ implode(', ', array_slice($row['helpers'], 2)) }}</div>@endif
            </td>
            <td class="num">{{ $money($row['helper_salary_cents']) }}</td>
            <td class="num">
                @if ($row['fuel_cents'] > 0 || empty($row['fuel_paid_by_owner']))
                    {{ $money($row['fuel_cents']) }}
                @endif
                @if (!empty($row['fuel_paid_by_owner']))
                    <div class="detail" style="white-space: normal;">Paid by owner (excluded)</div>
                @endif
            </td>
            <td class="num">{{ $money($row['allowance_cents']) }}</td><td class="num">{{ $money($row['total_wages_cents']) }}</td>
            <td class="num">{{ $money($row['commission_cents']) }}<br><span class="detail">{{ rtrim(rtrim(number_format($row['fleet_keeps_bp'] / 100, 2, '.', ''), '0'), '.') }}%</span></td>
            <td class="num">{{ $money($row['run_net_cents']) }}</td>
        </tr>
    @empty
        <tr><td colspan="15">No trips included in this statement.</td></tr>
    @endforelse
        <tr class="total">
            <td colspan="4">TRIP TOTALS</td><td class="num">{{ $money($cutoff['gross_cents']) }}</td><td></td>
            <td class="num">{{ $money((int) $rows->sum('driver_salary_cents')) }}</td><td colspan="2"></td>
            <td class="num">{{ $money((int) $rows->sum('helper_salary_cents')) }}</td><td class="num">{{ $money((int) $rows->sum('fuel_cents')) }}</td>
            <td class="num">{{ $money((int) $rows->sum('allowance_cents')) }}</td><td class="num">{{ $money((int) $rows->sum('total_wages_cents')) }}</td>
            <td class="num">{{ $money($cutoff['commission_cents']) }}</td><td class="num">{{ $money((int) $rows->sum('run_net_cents')) }}</td>
        </tr>
    </tbody>
</table>
@if ($fuelCharges->isNotEmpty())
<h2>Daily fuel expenses</h2>
<p class="fuel-note">These amounts are included in the fuel deduction below. Fuel paid by the owner is excluded.</p>
<table class="grid">
    <thead><tr>
        <th style="width:12%">Date</th><th style="width:13%">Plate #</th><th style="width:23%">Source</th>
        <th style="width:26%">Receipt number</th><th class="num" style="width:10%">Litres</th><th class="num" style="width:16%">Amount (PHP)</th>
    </tr></thead>
    <tbody>
    @foreach ($fuelCharges as $fuel)
        <tr>
            <td>{{ $fuel['on'] }}</td><td>{{ $fuel['plate'] }}</td>
            <td>{{ match ($fuel['source']) { 'fill' => 'Fuel Expense', 'ledger' => 'Truck sheet', default => $fuel['label'] } }}</td>
            <td>{{ $fuel['receipt_no'] ?? 'Not recorded' }}</td>
            <td class="num">{{ $fuel['litres'] === null ? '—' : number_format($fuel['litres'], 2) }}</td>
            <td class="num">{{ $money($fuel['cents']) }}</td>
        </tr>
    @endforeach
        <tr class="total"><td colspan="5">TOTAL FUEL EXPENSES</td><td class="num">{{ $money($cutoff['fuel_cents']) }}</td></tr>
    </tbody>
</table>
@endif
<table class="summary">
    <tr><td>Trip income</td><td class="num">{{ $money($cutoff['gross_cents']) }}</td></tr>
    <tr><td>Less admin fee</td><td class="num">{{ $money($cutoff['commission_cents']) }}</td></tr>
    <tr><td>Less wages and allowance</td><td class="num">{{ $money($cutoff['wages_cents'] + $cutoff['allowance_cents']) }}</td></tr>
    <tr><td>Less fuel expenses</td><td class="num">{{ $money($cutoff['fuel_cents']) }}</td></tr>
    @if ($cutoff['maintenance_cents'] !== 0)<tr><td>Less maintenance</td><td class="num">{{ $money($cutoff['maintenance_cents']) }}</td></tr>@endif
    @if ($cost_adjustment_cents !== 0)<tr><td>Settlement cost adjustment</td><td class="num">{{ $money($cost_adjustment_cents) }}</td></tr>@endif
    <tr class="total"><td>{{ $cutoff['net_cents'] < 0 ? 'Amount owed by owner' : 'Net amount to owner' }}</td><td class="num">{{ $money(abs($cutoff['net_cents'])) }}</td></tr>
</table>
<table class="signatures"><tr>
    <td>Prepared by<span class="line"></span>Name and signature</td>
    <td>Reviewed by<span class="line"></span>Name and signature</td>
    <td>Approved by<span class="line"></span>Name and signature</td>
    <td>Payment received by<span class="line"></span>Name, signature and date</td>
</tr></table>
</body>
</html>
