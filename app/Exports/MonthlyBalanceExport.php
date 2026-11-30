<?php

namespace App\Exports;

use App\Models\BusinessSetting;
use App\Repositories\SalesAnalyticsRepository;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class MonthlyBalanceExport implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithMapping, WithStyles
{
    protected $startMonthOrYear;

    protected $endMonth;

    protected string $fiscalFilter;

    protected bool $includeExpenses;

    protected SalesAnalyticsRepository $repository;

    public function __construct(
        $startMonthOrYear = null,
        $endMonth = null,
        ?SalesAnalyticsRepository $repository = null,
        string $fiscalFilter = 'all',
        ?bool $includeExpenses = null
    ) {
        $this->startMonthOrYear = $startMonthOrYear ?? Carbon::now()->subMonths(5)->format('Y-m');
        $this->endMonth = $endMonth;
        $this->repository = $repository ?? app(SalesAnalyticsRepository::class);
        $this->fiscalFilter = $fiscalFilter;
        if ($includeExpenses !== null) {
            $this->includeExpenses = $includeExpenses;
        } else {
            $hasSettings = BusinessSetting::whereIn('key', ['app_plan', 'license_features_dict'])->exists();
            $this->includeExpenses = $hasSettings ? BusinessSetting::isFeatureEnabled('expenses') : true;
        }
    }

    public function collection()
    {
        $data = $this->repository->getMonthlyBalance(
            $this->startMonthOrYear,
            $this->endMonth,
            $this->fiscalFilter,
            $this->includeExpenses
        );

        return collect($data['months'] ?? []);
    }

    public function headings(): array
    {
        if ($this->includeExpenses) {
            return [
                'Mes / Período',
                'Tickets Emitidos',
                'Facturación Total',
                'Costo de Mercadería',
                'Gastos Operativos',
                'Resultado Neto',
                'Margen Neto (%)',
            ];
        }

        return [
            'Mes / Período',
            'Tickets Emitidos',
            'Facturación Total',
            'Costo de Mercadería',
            'Ganancia Bruta',
            'Margen Bruto (%)',
        ];
    }

    public function map($row): array
    {
        $data = is_array($row) ? $row : (array) $row;
        $date = Carbon::parse(($data['period'] ?? now()->format('Y-m')).'-01');
        $revenueWithCost = (float) ($data['revenue_with_cost'] ?? $data['total_revenue'] ?? 0);
        $grossProfit = (float) ($data['gross_profit'] ?? $data['total_profit'] ?? 0);
        $totalExpenses = (float) ($data['total_expenses'] ?? 0);
        $totalProfit = (float) ($data['total_profit'] ?? 0);

        if ($this->includeExpenses) {
            $margin = $revenueWithCost > 0 ? ($totalProfit / $revenueWithCost) : 0;

            return [
                ucfirst($date->translatedFormat('F Y')),
                (int) ($data['transactions'] ?? 0),
                (float) ($data['total_revenue'] ?? 0),
                (float) ($data['total_cost'] ?? 0),
                $totalExpenses,
                $totalProfit,
                $margin,
            ];
        }

        $grossMargin = $revenueWithCost > 0 ? ($grossProfit / $revenueWithCost) : 0;

        return [
            ucfirst($date->translatedFormat('F Y')),
            (int) ($data['transactions'] ?? 0),
            (float) ($data['total_revenue'] ?? 0),
            (float) ($data['total_cost'] ?? 0),
            $grossProfit,
            $grossMargin,
        ];
    }

    public function columnFormats(): array
    {
        if ($this->includeExpenses) {
            return [
                'C' => NumberFormat::FORMAT_CURRENCY_USD_SIMPLE,
                'D' => NumberFormat::FORMAT_CURRENCY_USD_SIMPLE,
                'E' => NumberFormat::FORMAT_CURRENCY_USD_SIMPLE,
                'F' => NumberFormat::FORMAT_CURRENCY_USD_SIMPLE,
                'G' => NumberFormat::FORMAT_PERCENTAGE_00,
            ];
        }

        return [
            'C' => NumberFormat::FORMAT_CURRENCY_USD_SIMPLE,
            'D' => NumberFormat::FORMAT_CURRENCY_USD_SIMPLE,
            'E' => NumberFormat::FORMAT_CURRENCY_USD_SIMPLE,
            'F' => NumberFormat::FORMAT_PERCENTAGE_00,
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['argb' => Color::COLOR_BLACK]],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'FFE0E0E0'],
                ],
            ],
        ];
    }
}
