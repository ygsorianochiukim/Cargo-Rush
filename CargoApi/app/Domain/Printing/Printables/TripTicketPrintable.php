<?php

declare(strict_types=1);

namespace App\Domain\Printing\Printables;

use App\Domain\Printing\Contracts\Printable;
use App\Domain\Printing\Support\Layout as L;
use App\Domain\Trip\Models\Trip;
use Illuminate\Support\Carbon;

class TripTicketPrintable implements Printable
{
    public const DARK = '#1f3b57';

    public const EXPENSES = ['Fuel Refill 1', 'Fuel Refill 2', 'Ticket Fees Total', 'Incidental (Parking/Scales)'];

    public function __construct(private readonly TripTicketValues $values) {}

    public function key(): string
    {
        return 'trip-ticket';
    }

    public function name(): string
    {
        return 'Trip ticket';
    }

    public function group(): string
    {
        return 'Operations';
    }

    public function description(): string
    {
        return 'Trip crew, vehicle size, route log, expenses and allowance approvals.';
    }

    public function orientation(): string
    {
        return 'portrait';
    }

    public function fields(): array
    {
        return TripTicketValues::fields();
    }

    public function tables(): array
    {
        return [
            'legs' => [
                ['key' => 'segment', 'label' => 'Leg / Stop', 'width' => 28],
                ['key' => 'location', 'label' => 'Store Description / Location', 'width' => 55],
                ['key' => 'time', 'label' => 'Actual Date & Time', 'align' => 'center', 'width' => 37],
                ['key' => 'odometer', 'label' => 'Odometer (KM)', 'align' => 'center', 'width' => 25],
                ['key' => 'signee', 'label' => 'Signee / Signature', 'align' => 'center', 'width' => 39],
            ],
            'expenses' => [
                ['key' => 'item', 'label' => 'Expense Item'],
                ['key' => 'receipt', 'label' => 'Receipt / PO Number', 'align' => 'center'],
                ['key' => 'price', 'label' => 'Price Per Liter', 'align' => 'center'],
                ['key' => 'liters', 'label' => 'Liters', 'align' => 'center'],
                ['key' => 'total', 'label' => 'Total Amount', 'align' => 'right'],
            ],
            'particulars' => TripTicketChecklistPrintable::particularColumns(),
        ];
    }

    public function defaults(): array
    {
        $label = ['size' => 8.5, 'bold' => true];
        $value = ['size' => 8.5, 'upper' => true, 'align' => 'center'];
        $tables = $this->tables();

        $grid = static function (string $prefix, float $top, array $rows) use ($label, $value): array {
            $elements = [L::line($prefix.'_box_top', 'Box top', 'top', 0, $top, 190, '#333333')];

            foreach ($rows as $i => $row) {
                $y = $top + 1.2 + $i * 6.5;
                [$l1, $v1, $l2, $v2] = $row + [null, null, null, null];
                $name = str_contains((string) $l1, '{{') ? 'Partner / other helpers' : trim((string) $l1, ':');
                $elements[] = L::text($prefix.'_l'.$i, $name, 'top', 1.5, $y, 32, $l1, $label);
                $elements[] = L::text($prefix.'_v'.$i, $name.' value', 'top', 34, $y, $l2 === null ? 155 : 60, $v1, $value);

                if ($l2 !== null) {
                    $elements[] = L::text($prefix.'_l'.$i.'b', trim($l2, ':'), 'top', 96, $y, 32, $l2, $label);
                    $elements[] = L::text($prefix.'_v'.$i.'b', trim($l2, ':').' value', 'top', 128, $y, 61, (string) $v2, $value);
                }

                $elements[] = L::line($prefix.'_rule'.$i, 'Row line', 'top', 0, $top + ($i + 1) * 6.5, 190, '#333333');
            }

            return $elements;
        };

        $approvals = [
            L::text('allowance_request', 'Allowance request type', 'bottom', 0, 0, 190, 'Request Type:  ☐ Fuel     ☐ Bank Transfer     ☐ Allowance     ☐ Other', ['size' => 8]),
        ];
        foreach ([
            ['Prepared by', 'Assistant Admin Manager', 'Elmer T. Magbago'],
            ['Approved by', 'Operations Manager', 'Yvert Glynn Soriano'],
            ['Approved by', 'General Manager', ''],
            ['Disbursed by', 'Assistant Finance Manager', 'Janet B. Sagrado'],
        ] as $column => [$role, $title, $name]) {
            $x = $column * 47.5;
            $approvals[] = L::text('allowance_role'.$column, $role, 'bottom', $x + 1, 6, 45, $role.':', ['size' => 8]);
            if ($name !== '') {
                $approvals[] = L::text('allowance_name'.$column, $title.' name', 'bottom', $x, 11, 47.5, $name, ['size' => 7, 'align' => 'center']);
            }
            $approvals[] = L::line('allowance_line'.$column, $role.' line', 'bottom', $x + 2.5, 15, 42.5, '#333333');
            $approvals[] = L::text('allowance_caption'.$column, $role.' caption', 'bottom', $x, 15.5, 47.5, 'Signature Over Printed Name', ['size' => 7, 'align' => 'center']);
            $approvals[] = L::text('allowance_title'.$column, $role.' title', 'bottom', $x, 19, 47.5, $title, ['size' => 7, 'italic' => true, 'align' => 'center']);
        }

        return L::make([
            L::image('logo', 'Logo', 'top', 0, 0, 16, 16),
            L::text('company_name', 'Company name', 'top', 19, 0.5, 170, '{{company.name}}', ['size' => 12, 'bold' => true, 'upper' => true]),
            L::text('company_details', 'Company details', 'top', 19, 6.5, 170, "VAT Registered TIN No: {{company.tin}}\n{{company.address}}\nEmail: {{company.email}} · Tel: {{company.phone}}", ['size' => 8]),
            L::text('title', 'Title', 'top', 0, 20, 190, 'Official Trip Ticket', ['size' => 11, 'bold' => true, 'upper' => true, 'align' => 'center']),

            ...$grid('crew', 26, [
                ['Trip Ticket No:', '{{trip.reference}}', 'Dispatch Date:', '{{trip.dispatch_date}}'],
                ['Start-off Date:', '{{trip.start_off_at}}'],
                ['Driver:', '{{crew.driver}}', 'License No.:', '{{crew.licence_no}}'],
                ['Helper 1:', '{{crew.helper_1}}', 'Helper 2:', '{{crew.helper_2}}'],
                ['{{crew.others_label}}', '{{crew.others}}'],
            ]),

            L::text('manifest_heading', 'Manifest heading', 'top', 0, 61.5, 190, 'Vehicle & Cargo Manifest', ['size' => 9.5, 'bold' => true, 'upper' => true]),
            ...$grid('manifest', 66.5, [
                ['Truck Model:', '{{vehicle.model}}', 'Plate / Body No.:', '{{vehicle.plate}}'],
                ['Client Name:', '{{customer.name}}', 'Waybill / DR No.:', ''],
                ['Cargo Details:', '{{trip.cargo}}', 'Weight / Volume:', '{{trip.weight}}'],
                ['Truck Size:', '{{vehicle.size}}'],
            ]),

            L::table('legs', 'Route, mileage and time log', 'legs', $tables['legs'], 1, ['title' => 'Route, Mileage & Time Log', 'color' => self::DARK, 'space_before' => 0]),
            L::table('expenses', 'Trip expenses and fuel', 'expenses', $tables['expenses'], 2, ['title' => 'Trip Expenses & Fuel Tracking', 'color' => self::DARK, 'space_before' => 3]),

            L::table('particulars', 'Allowance disbursement', 'particulars', $tables['particulars'], 3, ['title' => 'Allowance Disbursement', 'color' => self::DARK, 'space_before' => 3]),
            ...$approvals,
            L::text('allowance_received', 'Disbursement receiver signature', 'bottom', 0, 27, 100, 'Received by / Signature: ___________________________', ['size' => 8]),
            L::text('allowance_received_at', 'Disbursement date and time', 'bottom', 104, 27, 86, 'Date / Time: ___________________________', ['size' => 8]),
            L::text('allowance_warning', 'Disbursement warning', 'bottom', 0, 33, 190, 'No funds released or units dispatched without complete approvals and compliance.', ['size' => 7.5, 'bold' => true, 'upper' => true, 'align' => 'center', 'color' => TripTicketChecklistPrintable::WARNING]),
        ], 97, 38, 10);
    }

    public function sample(): array
    {
        return $this->data($this->values->sample());
    }

    /**
     * @param  array<string, mixed>  $ticket
     * @return array<string, mixed>
     */
    public function data(array $ticket): array
    {
        $values = TripTicketValues::values($ticket);
        $issuer = $ticket['issuer'] ?? [];
        foreach (['address' => 'address', 'email' => 'contact_email', 'phone' => 'contact_phone', 'tin' => 'tin'] as $field => $key) {
            $values['company.'.$field] = $issuer[$key] ?? $values['company.'.$field];
        }
        $legs = $ticket['trip']['route_legs'];

        return [
            'pages' => [[
                'values' => $values,
                'tables' => [
                    'legs' => [
                        'rows' => array_map(static fn (array $leg) => [
                            'segment' => $leg['segment'],
                            'location' => $leg['location'],
                            'time' => $leg['at'] === null
                                ? ($leg['dropoff'] ? '________________' : ' ')
                                : Carbon::parse($leg['at'])->timezone(Trip::REFERENCE_TIMEZONE)->format('M j, Y, g:i A'),
                            'odometer' => '',
                            'signee' => $leg['dropoff'] ? implode("\n", array_filter([$leg['signee'], '________________'])) : '',
                        ], $legs),
                        'foot' => [['segment' => 'TOTAL', 'location' => '', 'time' => '', 'odometer' => '']],
                    ],
                    'expenses' => [
                        'rows' => array_map(static fn (string $item) => [
                            'item' => $item,
                            'receipt' => ' ',
                            'price' => '',
                            'liters' => '',
                            'total' => '',
                        ], self::EXPENSES),
                        'foot' => [['item' => 'TOTAL', 'receipt' => '', 'price' => '', 'liters' => '', 'total' => '']],
                    ],
                    'particulars' => TripTicketChecklistPrintable::particulars($values),
                ],
            ]],
        ];
    }
}
