<?php

namespace App\Repositories;

use App\Models\SaleItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SalesAnalyticsRepository
{
    /**
     * Aplica filtro por condición fiscal de la venta ('all' | 'fiscal' | 'non_fiscal').
     */
    public function applyFiscalFilter($query, ?string $fiscalFilter = 'all'): void
    {
        if ($fiscalFilter === 'fiscal') {
            $query->where(function ($fq) {
                $fq->whereIn('sales.invoice_status', ['invoiced', 'authorized', 'pending'])
                    ->orWhereExists(function ($eq) {
                        $eq->select(DB::raw(1))
                            ->from('electronic_invoices')
                            ->whereColumn('electronic_invoices.sale_id', 'sales.id')
                            ->whereIn('electronic_invoices.status', ['authorized', 'pending']);
                    });
            });
        } elseif ($fiscalFilter === 'non_fiscal') {
            $query->where(function ($fq) {
                $fq->whereNull('sales.invoice_status')
                    ->orWhereIn('sales.invoice_status', ['not_invoiced', 'none', '']);
            })->whereNotExists(function ($eq) {
                $eq->select(DB::raw(1))
                    ->from('electronic_invoices')
                    ->whereColumn('electronic_invoices.sale_id', 'sales.id')
                    ->whereIn('electronic_invoices.status', ['authorized', 'pending']);
            });
        }
    }

    /**
     * Obtiene el reporte de rentabilidad agrupado por Rubro, Categoría o Marca.
     *
     * @param  string  $startDate  Fecha inicio (Y-m-d)
     * @param  string  $endDate  Fecha fin (Y-m-d)
     * @param  string  $groupBy  'category', 'brand' o 'rubro'
     * @param  mixed  $rubroFilter  ID único o array de IDs de rubros para filtrar/comparar
     * @param  string|null  $fiscalFilter  'all', 'fiscal' o 'non_fiscal'
     */
    public function getProfitReport(string $startDate, string $endDate, string $groupBy = 'category', mixed $rubroFilter = null, ?string $fiscalFilter = 'all'): Collection
    {
        $query = SaleItem::join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id');

        $productNameExpr = "COALESCE(products.name, sale_items.custom_description, sale_items.product_name, 'Ítem Temporal')";
        $productIdExpr = 'COALESCE(products.id, 0)';

        if ($groupBy === 'rubro') {
            $query->leftJoin('categories', 'categories.id', '=', 'products.category_id')
                ->leftJoin('rubros', 'rubros.id', '=', 'categories.rubro_id')
                ->selectRaw("COALESCE(rubros.name, 'Sin Rubro') as group_name, rubros.id as group_id, {$productIdExpr} as product_id, {$productNameExpr} as product_name");
            $groupFields = ['rubros.id', 'rubros.name'];
        } elseif ($groupBy === 'brand') {
            $query->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
                ->selectRaw("COALESCE(brands.name, 'Sin Marca') as group_name, products.brand_id as group_id, {$productIdExpr} as product_id, {$productNameExpr} as product_name");
            $groupFields = ['products.brand_id', 'brands.name'];
        } else {
            $query->leftJoin('categories', 'categories.id', '=', 'products.category_id')
                ->selectRaw("COALESCE(categories.name, 'Sin Categoría') as group_name, products.category_id as group_id, {$productIdExpr} as product_id, {$productNameExpr} as product_name");
            $groupFields = ['products.category_id', 'categories.name'];
        }

        if ($rubroFilter !== null && $rubroFilter !== '' && $rubroFilter !== []) {
            $rawIds = is_array($rubroFilter) ? $rubroFilter : [$rubroFilter];
            $ids = [];
            foreach ($rawIds as $item) {
                if (is_string($item) && str_contains($item, ',')) {
                    $ids = array_merge($ids, explode(',', $item));
                } else {
                    $ids[] = $item;
                }
            }

            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));

            if (! empty($cleanIds)) {
                if ($groupBy === 'rubro') {
                    $query->whereIn('rubros.id', $cleanIds);
                } elseif ($groupBy === 'category') {
                    $query->whereIn('categories.rubro_id', $cleanIds);
                } else {
                    $query->leftJoin('categories as filter_categories', 'filter_categories.id', '=', 'products.category_id');
                    $query->whereIn('filter_categories.rubro_id', $cleanIds);
                }
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->endOfDay();
        if ($start->gt($end)) {
            [$start, $end] = [Carbon::parse($endDate)->startOfDay(), Carbon::parse($startDate)->endOfDay()];
        }

        $this->applyFiscalFilter($query, $fiscalFilter);

        $productStats = $query->selectRaw('
                SUM(sale_items.quantity) as items_sold,
                SUM(sale_items.subtotal) as total_revenue,
                SUM(
                    CASE
                        WHEN sale_items.unit_cost_price IS NOT NULL AND sale_items.unit_cost_price > 0
                        THEN sale_items.subtotal - (sale_items.unit_cost_price * sale_items.quantity)
                        WHEN products.cost_price IS NOT NULL AND products.cost_price > 0
                        THEN sale_items.subtotal - (products.cost_price * sale_items.quantity)
                        ELSE 0
                    END
                ) as total_profit,
                SUM(
                    CASE
                        WHEN (sale_items.unit_cost_price IS NOT NULL AND sale_items.unit_cost_price > 0)
                          OR (products.cost_price IS NOT NULL AND products.cost_price > 0)
                        THEN sale_items.subtotal
                        ELSE 0
                    END
                ) as revenue_with_cost,
                COUNT(CASE
                    WHEN (sale_items.unit_cost_price IS NOT NULL AND sale_items.unit_cost_price > 0)
                      OR (products.cost_price IS NOT NULL AND products.cost_price > 0)
                    THEN 1
                END) as items_with_cost,
                COUNT(*) as total_items,
                COUNT(DISTINCT sales.id) as tickets_count,
                MAX(COALESCE(products.sales_count, 0)) as pos_sales_count,
                MAX(COALESCE(products.stock, 0)) as current_stock,
                MAX(COALESCE(products.is_sold_by_weight, 0)) as is_sold_by_weight
            ')
            ->whereBetween('sales.created_at', [$start, $end])
            ->where('sales.status', 'completed')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('customers')
                    ->whereColumn('customers.id', 'sales.customer_id')
                    ->where('customers.is_internal_account', true);
            })
            ->groupBy(array_merge($groupFields, [DB::raw($productIdExpr), DB::raw($productNameExpr)]))
            ->get();

        return $productStats->groupBy('group_name')->map(function ($items, $groupName) {
            $groupId = $items->first()->group_id ?? null;

            return [
                'category_name' => $groupName, // Manteniendo key legacy para el frontend
                'group_name' => $groupName,
                'rubro_name' => $groupName,
                'group_id' => $groupId,
                'rubro_id' => $groupId,
                'items_sold' => (float) $items->sum('items_sold'),
                'total_revenue' => round((float) $items->sum('total_revenue'), 2),
                'total_profit' => round((float) $items->sum('total_profit'), 2),
                'revenue_with_cost' => round((float) $items->sum('revenue_with_cost'), 2),
                'items_with_cost' => (int) $items->sum('items_with_cost'),
                'total_items' => (int) $items->sum('total_items'),
                'tickets_count' => (int) $items->sum('tickets_count'),
                'products' => $items->sortByDesc('total_revenue')->map(function ($prod) {
                    return [
                        'product_id' => $prod->product_id,
                        'product_name' => $prod->product_name,
                        'items_sold' => (float) $prod->items_sold,
                        'tickets_count' => (int) ($prod->tickets_count ?? 0),
                        'pos_sales_count' => (int) ($prod->pos_sales_count ?? 0),
                        'current_stock' => (float) ($prod->current_stock ?? 0),
                        'is_sold_by_weight' => (bool) ($prod->is_sold_by_weight ?? false),
                        'total_revenue' => round((float) $prod->total_revenue, 2),
                        'total_profit' => round((float) $prod->total_profit, 2),
                        'revenue_with_cost' => round((float) $prod->revenue_with_cost, 2),
                        'items_with_cost' => (int) $prod->items_with_cost,
                        'total_items' => (int) $prod->total_items,
                    ];
                })->values(),
            ];
        })->sortByDesc('total_revenue')->values();
    }

    /**
     * Obtiene el balance mensual financiero consolidado (excluye cuentas internas y deduce egresos
     * operativos únicamente cuando la licencia incluye el módulo de Gastos `$includeExpenses`).
     *
     * @param  string|int  $startMonthOrYear  Año (ej. 2026) o mes inicial (ej. '2026-01')
     * @param  string|null  $endMonth  Mes final opcional (ej. '2026-12')
     */
    public function getMonthlyBalance(
        string|int $startMonthOrYear,
        ?string $endMonth = null,
        ?string $fiscalFilter = 'all',
        bool $includeExpenses = true
    ): array {
        if ($endMonth === null) {
            if (is_int($startMonthOrYear) || (is_numeric($startMonthOrYear) && strlen((string) $startMonthOrYear) === 4)) {
                $startMonth = "{$startMonthOrYear}-01";
                $endMonth = "{$startMonthOrYear}-12";
            } else {
                $startMonth = (string) $startMonthOrYear;
                $endMonth = (string) $startMonthOrYear;
            }
        } else {
            $startMonth = (string) $startMonthOrYear;
            $endMonth = (string) $endMonth;
        }

        $startDate = Carbon::parse($startMonth.'-01')->startOfMonth();
        $endDate = Carbon::parse($endMonth.'-01')->endOfMonth();

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $periodSql = $isSqlite ? "strftime('%Y-%m', sales.created_at)" : "DATE_FORMAT(sales.created_at, '%Y-%m')";

        $query = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.status', 'completed')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('customers')
                    ->whereColumn('customers.id', 'sales.customer_id')
                    ->where('customers.is_internal_account', true);
            })
            ->whereBetween('sales.created_at', [
                $startDate->toDateTimeString(),
                $endDate->toDateTimeString(),
            ]);

        $this->applyFiscalFilter($query, $fiscalFilter);

        $freightInCostSql = SaleItem::hasFreightCostColumn()
            ? 'SUM(CASE WHEN sale_items.unit_freight_cost IS NOT NULL AND sale_items.unit_freight_cost > 0 THEN sale_items.unit_freight_cost * sale_items.quantity ELSE 0 END)'
            : '0';

        $rows = $query->selectRaw("
                {$periodSql} as period,
                SUM(sale_items.subtotal)               as total_revenue,
                SUM(
                    CASE
                        WHEN sale_items.unit_cost_price IS NOT NULL AND sale_items.unit_cost_price > 0
                        THEN sale_items.unit_cost_price * sale_items.quantity
                        WHEN products.cost_price IS NOT NULL AND products.cost_price > 0
                        THEN products.cost_price * sale_items.quantity
                        ELSE 0
                    END
                )                                       as total_cost,
                {$freightInCostSql}                     as total_freight_in_cost,
                SUM(
                    CASE
                        WHEN sale_items.unit_cost_price IS NOT NULL AND sale_items.unit_cost_price > 0
                        THEN sale_items.subtotal - (sale_items.unit_cost_price * sale_items.quantity)
                        WHEN products.cost_price IS NOT NULL AND products.cost_price > 0
                        THEN sale_items.subtotal - (products.cost_price * sale_items.quantity)
                        ELSE 0
                    END
                )                                       as total_profit,
                SUM(
                    CASE
                        WHEN (sale_items.unit_cost_price IS NOT NULL AND sale_items.unit_cost_price > 0)
                          OR (products.cost_price IS NOT NULL AND products.cost_price > 0)
                        THEN sale_items.subtotal
                        ELSE 0
                    END
                )                                       as revenue_with_cost,
                COUNT(DISTINCT sales.id)               as transactions
            ")
            ->groupByRaw($periodSql)
            ->orderByRaw('period ASC')
            ->get();

        $months = $rows->map(function ($row) use ($includeExpenses) {
            $date = Carbon::parse($row->period.'-01');

            $grossProfit = round((float) $row->total_profit, 2);
            $totalCost = round((float) $row->total_cost, 2);
            $totalFreightInCost = round((float) ($row->total_freight_in_cost ?? 0), 2);
            $revenueWithCost = round((float) $row->revenue_with_cost, 2);

            $effectiveExpenses = 0.0;
            if ($includeExpenses) {
                // Buscar gastos operativos (expenses) para este mes
                // REP-03 + v2.2.1: Excluir devoluciones automáticas ('refund') y fletes ya capitalizados
                // en el costo de mercadería ('freight_capitalized') para jamás duplicar pérdida.
                $rawExpenses = DB::table('cash_movements')
                    ->where('type', 'expense')
                    ->where(function ($q) {
                        $q->whereNull('category')
                            ->orWhereNotIn('category', ['refund', 'freight_capitalized']);
                    })
                    ->whereNull('deleted_at')
                    ->whereBetween('created_at', [
                        $date->copy()->startOfMonth()->toDateTimeString(),
                        $date->copy()->endOfMonth()->toDateTimeString(),
                    ])->sum('amount');

                $effectiveExpenses = round((float) $rawExpenses, 2);
            }

            $effectiveProfit = $includeExpenses
                ? round($grossProfit - $effectiveExpenses, 2)
                : $grossProfit;

            $grossMarginPct = $revenueWithCost > 0
                ? round(($grossProfit / $revenueWithCost) * 100, 1)
                : 0.0;

            $marginPct = $revenueWithCost > 0
                ? round(($effectiveProfit / $revenueWithCost) * 100, 1)
                : 0.0;

            return [
                'period' => $row->period,
                'label' => $date->translatedFormat('M Y'),
                'total_revenue' => round((float) $row->total_revenue, 2),
                'total_cost' => $totalCost,
                'total_freight_in_cost' => $totalFreightInCost,
                'gross_profit' => $grossProfit,
                'total_expenses' => $effectiveExpenses,
                'total_outflows' => round($totalCost + $effectiveExpenses, 2),
                'total_profit' => $effectiveProfit,
                'transactions' => (int) $row->transactions,
                'gross_margin_pct' => $grossMarginPct,
                'margin_pct' => $marginPct,
                'revenue_with_cost' => $revenueWithCost,
            ];
        });

        $grandRevenue = round((float) $months->sum('total_revenue'), 2);
        $grandCost = round((float) $months->sum('total_cost'), 2);
        $grandFreightInCost = round((float) $months->sum('total_freight_in_cost'), 2);
        $grandGrossProfit = round((float) $months->sum('gross_profit'), 2);
        $grandExpenses = round((float) $months->sum('total_expenses'), 2);
        $grandOutflows = round($grandCost + $grandExpenses, 2);
        $grandProfit = round((float) $months->sum('total_profit'), 2);
        $grandRWC = (float) $rows->sum('revenue_with_cost');
        $grandGrossMargin = $grandRWC > 0 ? round(($grandGrossProfit / $grandRWC) * 100, 1) : 0.0;
        $grandMargin = $grandRWC > 0 ? round(($grandProfit / $grandRWC) * 100, 1) : 0.0;

        return [
            'expenses_included' => $includeExpenses,
            'months' => $months,
            'totals' => [
                'total_revenue' => $grandRevenue,
                'total_cost' => $grandCost,
                'total_freight_in_cost' => $grandFreightInCost,
                'gross_profit' => $grandGrossProfit,
                'total_expenses' => $grandExpenses,
                'total_outflows' => $grandOutflows,
                'total_profit' => $grandProfit,
                'avg_gross_margin_pct' => $grandGrossMargin,
                'avg_margin_pct' => $grandMargin,
                'expenses_included' => $includeExpenses,
            ],
        ];
    }
}
