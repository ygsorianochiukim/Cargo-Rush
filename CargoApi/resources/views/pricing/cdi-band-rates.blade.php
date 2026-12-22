<div class="summary">
    <p><strong>Prepared for</strong> {{ $account }}</p>
    @if ($cdiFuelMode === 'none')
        <p>These rates currently have no diesel adjustment.</p>
    @elseif ($cdiDieselPrice !== null)
        <p><strong>{{ $cdiFuelMode === 'fixed' ? 'Fixed' : 'Latest recorded' }} diesel price</strong> {{ $money($cdiDieselPrice) }}/L</p>
    @else
        <p>Diesel adjustments use the recorded diesel price when available.</p>
    @endif
    <p>Trip prices are estimates and may change during the trip. Distance, load, diesel and applicable additional billing affect the final price.</p>
</div>

<table class="rates band-rates" aria-label="Customer trucking rates by distance band">
    <thead><tr>
        <th scope="col" style="width: 16%">Distance band</th>
        <th scope="col" style="width: 29%">Vehicle or rate</th>
        <th scope="col" class="number" style="width: 17%">Base fare</th>
        <th scope="col" style="width: 18%">Distance and load</th>
        <th scope="col" style="width: 20%">Diesel terms</th>
    </tr></thead>
    <tbody>
        @foreach ($cdiBands as $rate)
            <tr>
                <th scope="row">{{ $rate['code'] }}<br><span class="detail">{{ $rate['range'] }}</span></th>
                <td>{{ $rate['vehicle'] }}</td>
                <td class="number"><strong>{{ $money($rate['base']) }}</strong></td>
                <td>
                    @if ($rate['perKm'])<p>{{ $money($rate['perKm']) }}/km</p>@endif
                    @if ($rate['perKg'])<p>{{ $money($rate['perKg']) }}/kg</p>@endif
                    @if ($rate['minimum'])<p>{{ $money($rate['minimum']) }} min.</p>@endif
                    @unless ($rate['perKm'] || $rate['perKg'] || $rate['minimum'])<span class="detail">-</span>@endunless
                </td>
                <td>
                    @if ($cdiFuelMode === 'none')
                        <span class="detail">-</span>
                    @else
                        <p>{{ $money($rate['dieselBaseline']) }}/L baseline</p>
                        @if ($rate['dieselStep'])
                            <p>±{{ $money($rate['dieselStep']) }} per whole {{ $currency }} 1/L change</p>
                        @else
                            <p>Percentage adjustment</p>
                        @endif
                    @endif
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
