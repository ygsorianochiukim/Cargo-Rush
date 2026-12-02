<?php

declare(strict_types=1);

namespace App\Domain\Printing\Services;

use App\Domain\Printing\Contracts\Printable;
use App\Domain\Printing\Models\PrintTemplate;
use App\Domain\Printing\Printables\AgingReportPrintable;
use App\Domain\Printing\Printables\AssetReportPrintable;
use App\Domain\Printing\Printables\BalanceSheetPrintable;
use App\Domain\Printing\Printables\IncomeStatementPrintable;
use App\Domain\Printing\Printables\InvoicePrintable;
use App\Domain\Printing\Printables\PayrollRegisterPrintable;
use App\Domain\Printing\Printables\PayslipPrintable;
use App\Domain\Printing\Printables\StatementOfAccountPrintable;
use App\Domain\Printing\Printables\TripTicketChecklistPrintable;
use App\Domain\Printing\Printables\TripTicketPrintable;
use App\Domain\Printing\Support\Layout;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PrintableRegistry
{
    /** @var array<int, class-string<Printable>> */
    public const PRINTABLES = [
        InvoicePrintable::class,
        StatementOfAccountPrintable::class,
        AgingReportPrintable::class,
        IncomeStatementPrintable::class,
        BalanceSheetPrintable::class,
        PayrollRegisterPrintable::class,
        PayslipPrintable::class,
        AssetReportPrintable::class,
        TripTicketPrintable::class,
        TripTicketChecklistPrintable::class,
    ];

    /** @return array<int, Printable> */
    public function all(): array
    {
        return array_map(static fn (string $class) => app($class), self::PRINTABLES);
    }

    public function find(string $key): Printable
    {
        foreach ($this->all() as $printable) {
            if ($printable->key() === $key) {
                return $printable;
            }
        }

        throw new NotFoundHttpException('There is no printable called '.$key.'.');
    }

    /** @return array<string, mixed> */
    public function layout(Printable $printable): array
    {
        $saved = PrintTemplate::query()->where('key', $printable->key())->value('layout');

        $defaults = $printable->defaults();

        if (! is_array($saved)) {
            return $defaults;
        }

        $layout = Layout::clean($saved, $defaults);
        $tripRecords = collect($defaults['elements'])->firstWhere('id', 'trip_records');

        if ($tripRecords !== null && ! collect($layout['elements'])->contains('id', 'trip_records')) {
            $layout['elements'][] = $tripRecords;
        }

        if ($printable instanceof TripTicketPrintable) {
            $this->upgradeTripTicket($layout, $defaults);
            $signee = collect($defaults['elements'])->firstWhere('id', 'legs')['columns'];
            $signee = collect($signee)->firstWhere('key', 'signee');
            foreach ($layout['elements'] as &$element) {
                if (($element['table'] ?? null) === 'legs' && ! collect($element['columns'])->contains('key', 'signee')) {
                    $element['columns'][] = [...$signee, 'width' => null];
                }
            }
            unset($element);
        }

        return $layout;
    }

    private function upgradeTripTicket(array &$layout, array $defaults): void
    {
        $removed = ['cert_top', 'cert_heading', 'cert_text', 'cert_sign_line', 'cert_sign', 'cert_date', 'cert_bottom',
            'received_heading', 'received_sign_line', 'received_sign', 'received_date'];
        $elements = collect($layout['elements'])->reject(fn (array $element): bool => in_array($element['id'], $removed, true));

        if (! $elements->contains('id', 'particulars') && ! $elements->contains('id', 'manifest_v3')) {
            $added = collect($defaults['elements'])->filter(fn (array $element): bool => in_array($element['id'], [
                'manifest_l3', 'manifest_v3', 'manifest_rule3', 'particulars',
            ], true) || str_starts_with($element['id'], 'allowance_'));
            $elements = $elements->concat($added);
            $layout['top_height'] = max($layout['top_height'], $defaults['top_height']);
            $layout['bottom_height'] = $defaults['bottom_height'];
        }

        $layout['elements'] = $elements->values()->all();
    }

    public function customised(Printable $printable): bool
    {
        return PrintTemplate::query()->where('key', $printable->key())->exists();
    }

    /** @param array<string, mixed> $layout */
    public function save(Printable $printable, array $layout): void
    {
        PrintTemplate::query()->updateOrCreate(
            ['key' => $printable->key()],
            ['layout' => Layout::clean($layout, $printable->defaults())],
        );
    }

    public function reset(Printable $printable): void
    {
        PrintTemplate::query()->where('key', $printable->key())->delete();
    }
}
