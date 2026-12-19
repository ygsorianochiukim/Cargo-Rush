<section aria-labelledby="additional-billing-heading">
    @php($showPesos = isset($truckRates) || (isset($routeFreightCents) && $currency === 'PHP'))
    <h2 id="additional-billing-heading">Additional charges</h2>
    <p class="additional-rate-note">Any charge already itemized in the quotation is included in its total. Other charges apply only when the listed condition is met. Confirm variable rates and separately quoted services before dispatch.</p>
    @foreach ($additionalCharges as $group)
        <div class="additional-rate-group">
            <h3>{{ $group['title'] }}</h3>
            <table class="additional-rates" aria-label="{{ $group['title'] }} rates">
                <thead><tr>
                    <th scope="col" style="width: 22%">Vehicle or service</th>
                    <th scope="col" style="width: 46%">When it applies</th>
                    <th scope="col">Charge</th>
                </tr></thead>
                @foreach ($group['terms'] as $term)
                    <tbody>
                        @foreach ($term['charges'] as $charge)
                            <tr>
                                @if ($loop->first)
                                    <th scope="rowgroup" rowspan="{{ count($term['charges']) }}">{{ $term['label'] }}</th>
                                @endif
                                <td>{{ $charge['when'] }}</td>
                                <td class="additional-rate-amount">
                                    {{ $showPesos ? str_replace('PHP ', '₱', $charge['rate']) : $charge['rate'] }}
                                    @if (isset($routeFreightCents, $charge['freight_bp']))
                                        @php($fee = \App\Domain\Billing\Services\TaxService::roundDiv($routeFreightCents * $charge['freight_bp'], 10000))
                                        <span class="estimate-amount">{{ $showPesos ? '₱' : $currency.' ' }}{{ number_format($fee / 100, 2) }} at this estimate</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table>
            @if (! empty($group['note']))
                <p class="additional-rate-note">{{ $group['note'] }}</p>
            @endif
        </div>
    @endforeach
</section>
