<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use Illuminate\Support\Str;

final class MarketingBrand
{
    public const NAME = 'Cargorush Logistics Trucking Services';

    private const FORMER_NAME = 'Cargorush Logistics, Inc.';

    public const TRUCK_LOGO = 'images/cargorush-trucking-services.png';

    public static function appliesTo(?string $company): bool
    {
        return $company !== null && in_array(str_replace('-', '', Str::slug($company)), [
            'cargorush', 'cargorushlogistics', 'cargorushlogisticsinc', 'cargorushtruckingservices', 'cargorushtruckingservicesinc',
            'cargorushlogisticstruckingservices',
        ], true);
    }

    public static function correctCaption(string $caption): string
    {
        return str_ireplace(self::FORMER_NAME, self::NAME, $caption);
    }

    public static function profile(): array
    {
        return [
            'mission' => 'Help businesses across Mindanao move goods safely and on time through dependable hauling, logistics tailored to each shipment, and clear updates from pickup to delivery.',
            'vision' => 'Be the logistics partner Mindanao businesses turn to first for dependable, accountable cargo transport.',
            'voice' => 'Direct, practical, and accountable. Lead with the decision, shipment status, or next action. Use specific route, cargo, ETA, or handover details when supplied.',
            'audience' => 'Mindanao business owners, procurement and logistics teams, and site managers in agriculture, manufacturing, retail, distribution, construction, food and consumer goods, and institutional operations.',
            'guidelines' => 'Use '.self::NAME.' whenever naming the company in a caption. Use “Speed You Can Trust” in title case. Focus on clear quotes, realistic ETAs, careful handling, shipment updates, and proof of delivery. Invite customers to request a free freight quote with pickup, delivery, cargo details, and their preferred date.',
        ];
    }

    public static function generationGuide(): array
    {
        return [
            'company' => self::NAME,
            'tagline' => 'Speed You Can Trust',
            'positioning' => 'Based in Cagayan de Oro, serving businesses across Mindanao with flexible hauling, local route knowledge, and clear updates through delivery.',
            'services' => [
                'Full truckload and less-than-truckload freight', 'Dedicated vehicles and recurring routes',
                'Consolidated deliveries', 'Inter-city and provincial delivery', 'Time-critical transport',
                'Project and heavy cargo subject to equipment availability', 'Shipment updates and proof of delivery',
            ],
            'commitments' => [
                'Online quote requests within one business hour during operating hours.',
                '24/7 dispatch supports active shipments. Office hours are Monday to Saturday, 8 a.m. to 6 p.m.',
                'Describe updates at pickup, in transit, and on delivery, with proof of delivery after sign-off.',
                'Confirm equipment, timing, and route before making booking commitments.',
            ],
            'visuals' => 'Use legible lettering, fleet or cargo-handling imagery, and route context when supplied. Use the official CargoRush Trucking Services logo in artwork headers and on pictured trucks. Use Archivo headings, Inter body, Brand Blue #15589C, Deep Blue #103F70, Brand Red #A11807, and Ice Blue #DFF0FF.',
        ];
    }
}
