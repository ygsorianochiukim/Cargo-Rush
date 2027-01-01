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
            @php
                // Bound each date span to ten trips (up to three store rows each).
                // Give long remarks their own date cell and the full store width.
                $longRemarks = static fn ($trip) => !$rental && mb_strlen(trim((string) $trip['remarks'])) > 60;
                $dateGroups = $rows->groupBy('date')->flatMap(static fn ($day) => $day->chunkWhile(
                    static fn ($trip, $key, $group) => $group->count() < 10 && !$longRemarks($trip) && !$longRemarks($group->last())
                ));
            @endphp
            @foreach ($dateGroups as $dayRows)
                @php
                    $date = $dayRows->first()['date'];
                    $storeChunks = $dayRows->map(static fn ($trip) => $rental || $trip['store_description'] !== null
                        ? [[]]
                        : array_chunk($trip['stores'] ?: [''], 20));
                    $dateSpan = $storeChunks->sum(static fn ($chunks) => count($chunks));
                @endphp
                @foreach ($dayRows as $index => $row)
                    @php($firstTripOfDay = $loop->first)
                    @php($remarks = $rental ? '' : trim((string) $row['remarks']))
                    @php($tripSpan = count($storeChunks[$index]))
                    @foreach ($storeChunks[$index] as $stores)
                        @php($hasRemarks = $loop->last && $remarks !== '')
                        @php($inlineRemarks = $hasRemarks && count($stores) <= 15 && !$longRemarks($row))
                        @php($startsDate = $firstTripOfDay && $loop->first)
                        <tr @class([$startsDate ? 'day-start' : 'day-continuation', 'stock-transfer' => $row['type'] === 'Stock transfer', 'with-remarks' => $remarks !== ''])>
                            @if ($startsDate)
                                <td class="center trip-date" rowspan="{{ $dateSpan }}">{{ $date }}</td>
                            @endif
                            @if ($loop->first)
                                <td class="center" rowspan="{{ $tripSpan }}">{{ $row['plate'] }}</td>
                                <td class="center" rowspan="{{ $tripSpan }}">{{ $row['drops'] ?: '-' }}</td>
                                <td rowspan="{{ $tripSpan }}">{{ $row['destination'] }}@if ($rental)<div>{{ $row['reference'] }}</div>@endif</td>
                            @endif
                            @if ($rental)
                                @if ($loop->first)
                                    @foreach ($columns as $key => $label)
                                        <td class="number" rowspan="{{ $tripSpan }}">{{ $formatCost($key, $row[$key]) }}</td>
                                    @endforeach
                                @endif
                            @elseif ($row['store_description'] !== null)
                                <td class="store-type">{{ $row['store_description'] }}@if ($hasRemarks)<div class="zone-remarks">{{ $remarks }}</div>@endif</td>
                            @else
                                <td class="stores">
                                    @if ($hasRemarks && !$row['stores'])
                                        <div class="zone-remarks">{{ $remarks }}</div>
                                    @else
                                    <table class="store-grid">
                                        <tr>
                                            @foreach ($inlineRemarks ? $stores : array_pad($stores, 20, '') as $store)
                                                <td style="width:5%">{{ $store }}</td>
                                            @endforeach
                                            @if ($inlineRemarks)
                                                <td class="zone-remarks" colspan="{{ 20 - count($stores) }}">{{ $remarks }}</td>
                                            @endif
                                        </tr>
                                    </table>
                                    @if ($hasRemarks && !$inlineRemarks)<div class="zone-remarks">{{ $remarks }}</div>@endif
                                    @endif
                                </td>
                            @endif
                            @if ($loop->first)
                                <td class="center" rowspan="{{ $tripSpan }}">{{ $row['zone'] }}</td>
                                @unless ($rental)<td class="center" rowspan="{{ $tripSpan }}">{{ $row['additional_zone'] }}</td>@endunless
                                <td class="number" rowspan="{{ $tripSpan }}">{{ $rental ? $row['display_rate'] : $money($row['rate_cents']) }}</td>
                                <td rowspan="{{ $tripSpan }}">{{ $row['size'] }}</td>
                            @endif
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
