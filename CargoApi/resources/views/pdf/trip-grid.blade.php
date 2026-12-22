        @if ($rental)
            @php
                $columns = [
                    'driver_salary' => 'Driver salary', 'helper_salary' => 'Helper salary',
                    'litres' => 'Fuel consumed (L)', 'fuel_cost' => 'Fuel cost', 'allowance' => 'Allowance',
                ];
                $formatCost = static fn ($key, $value) => $value === null ? '—'
                    : ($key === 'litres' ? number_format($value, 2) : $money($value));
            @endphp
        @endif
        <p class="grid-title">TRIP BILLING</p>
        <table class="trips">
            <thead>
            <tr>
                <th style="width:7%">Date</th><th style="width:7%">Plate no.</th><th style="width:5%">No. of drops</th>
                <th style="width:14%">Destination{{ $rental ? ' / Trip reference' : '' }}</th>
                @if ($rental)
                    @foreach ($columns as $label)
                        <th style="width:9.8%">{{ $label }}</th>
                    @endforeach
                @else
                    <th style="width:43%">Store description</th>
                @endif
                <th style="width:4%">Zone</th>
                @unless ($rental)<th style="width:6%">Additional Zone</th>@endunless
                <th style="width:8%">Rates</th><th style="width:6%">Remarks</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($rows->groupBy('date') as $date => $dayRows)
                @foreach ($dayRows as $row)
                    @php($firstTripOfDay = $loop->first)
                    @php($remarks = $rental ? '' : trim((string) $row['remarks']))
                    @foreach (array_chunk($row['stores'] ?: [''], 20) as $stores)
                        @php($hasRemarks = $loop->last && $remarks !== '')
                        <tr @class(['day-start' => $firstTripOfDay && $loop->first, 'stock-transfer' => $row['type'] === 'Stock transfer', 'with-remarks' => $remarks !== ''])>
                            <td class="center">{{ $firstTripOfDay && $loop->first ? $date : '' }}</td>
                            <td class="center">{{ $loop->first ? $row['plate'] : '' }}</td>
                            <td class="center">{{ $loop->first ? ($row['drops'] ?: '-') : '' }}</td>
                            <td>{{ $loop->first ? $row['destination'] : 'Stores continued' }}@if ($rental && $loop->first)<div>{{ $row['reference'] }}</div>@endif</td>
                            @if ($rental)
                                @foreach ($columns as $key => $label)
                                    <td class="number">{{ $formatCost($key, $row[$key]) }}</td>
                                @endforeach
                            @elseif ($row['store_description'] !== null)
                                <td class="store-type">{{ $row['store_description'] }}@if ($hasRemarks)<div class="zone-remarks">{{ $remarks }}</div>@endif</td>
                            @else
                                <td class="stores">
                                    @if ($hasRemarks && !$row['stores'])
                                        <div class="zone-remarks">{{ $remarks }}</div>
                                    @else
                                    <table class="store-grid">
                                        <tr>
                                            @foreach ($hasRemarks && count($stores) <= 15 ? $stores : array_pad($stores, 20, '') as $store)
                                                <td style="width:5%">{{ $store }}</td>
                                            @endforeach
                                            @if ($hasRemarks && count($stores) <= 15)
                                                <td class="zone-remarks" colspan="{{ 20 - count($stores) }}">{{ $remarks }}</td>
                                            @endif
                                        </tr>
                                    </table>
                                    @if ($hasRemarks && count($stores) > 15)<div class="zone-remarks">{{ $remarks }}</div>@endif
                                    @endif
                                </td>
                            @endif
                            <td class="center">{{ $loop->first ? $row['zone'] : '' }}</td>
                            @unless ($rental)<td class="center">{{ $loop->first ? $row['additional_zone'] : '' }}</td>@endunless
                            <td class="number">{{ $loop->first ? ($rental ? $row['display_rate'] : $money($row['rate_cents'])) : '' }}</td>
                            <td>{{ $loop->first ? $row['size'] : '' }}@if ($loop->first && $row['fuel_paid_by_owner'])<div>KFuel paid by owner</div>@endif</td>
                        </tr>
                    @endforeach
                @endforeach
            @endforeach
            <tr class="rate-total">
                @if ($rental)
                    <td colspan="4">TRIP TOTALS · {{ count($rows) }} delivered {{ count($rows) === 1 ? 'trip' : 'trips' }}</td>
                    @foreach ($columns as $key => $label)
                        <td class="number">{{ $formatCost($key, $rows->whereNotNull($key)->isEmpty() ? null : $rows->sum($key)) }}</td>
                    @endforeach
                    <td></td><td class="number">{{ $rateTotal }}</td>
                @else
                    <td colspan="7">TOTAL RATES BEFORE VAT</td><td class="number">{{ $money($section['subtotal_cents']) }}</td>
                @endif
                <td></td>
            </tr>
            </tbody>
        </table>
