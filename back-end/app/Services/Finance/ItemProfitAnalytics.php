<?php

namespace App\Services\Finance;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ItemProfitAnalytics
{
    private const SALES = '(l.quantity * l.sale_price_snapshot)';

    private const COST = '(l.quantity * l.production_cost_snapshot)';

    public function __construct(private FinanceAccess $access, private ItemProfitCatalog $catalog) {}

    public function branch(User $actor, string $uuid): int
    {
        return $this->access->branch($actor, $uuid)->id;
    }

    public function period(string $preset, ?string $from = null, ?string $to = null): array
    {
        $today = CarbonImmutable::today('Asia/Riyadh');
        $week = $today->startOfWeek(CarbonImmutable::SUNDAY);
        $month = $today->startOfMonth();

        return match ($preset) {
            'all' => ['from' => null, 'to' => null],
            'custom' => $from && $to && $from <= $to ? ['from' => $from, 'to' => $to]
                : throw ValidationException::withMessages(['from' => 'حدد بداية ونهاية فترة المبيعات بالترتيب.']),
            'yesterday' => ['from' => $today->subDay()->toDateString(), 'to' => $today->subDay()->toDateString()],
            'week' => ['from' => $week->toDateString(), 'to' => $week->addDays(6)->toDateString()],
            'last_week' => ['from' => $week->subWeek()->toDateString(), 'to' => $week->subDay()->toDateString()],
            'month' => ['from' => $month->toDateString(), 'to' => $month->endOfMonth()->toDateString()],
            'last_month' => ['from' => $month->subMonth()->toDateString(), 'to' => $month->subDay()->toDateString()],
            default => ['from' => $today->toDateString(), 'to' => $today->toDateString()],
        };
    }

    private function table(string $name): Builder
    {
        return DB::connection('item_profits')->table($name);
    }

    private function reports(int $branch, array $period, string $status = 'approved'): Builder
    {
        return $this->table('item_profit_reports as r')->where('r.branch_id', $branch)->where('r.status', $status)
            ->when($period['from'], fn (Builder $q) => $q->where('r.sales_from', '>=', $period['from'])->where('r.sales_to', '<=', $period['to']));
    }

    private function lines(int $branch, array $period): Builder
    {
        return $this->reports($branch, $period)->join('item_profit_report_lines as l', 'l.report_id', '=', 'r.id')
            ->where('l.excluded', false)->whereNotNull('l.item_id')->where('l.quantity', '>', 0)
            ->whereNotNull('l.sale_price_snapshot')->whereNotNull('l.production_cost_snapshot');
    }

    private function amounts(Builder $query): Builder
    {
        return $query->selectRaw('COALESCE(SUM(l.quantity), 0) AS quantity, COALESCE(SUM('.self::SALES.'), 0) AS sales,
            COALESCE(SUM('.self::COST.'), 0) AS cost, COALESCE(SUM('.self::SALES.' - '.self::COST.'), 0) AS profit');
    }

    private function ratio(string $part, string $total, bool $percent = false): ?string
    {
        return bccomp($total, '0', 6) === 0 ? null : bcdiv($percent ? bcmul($part, '100', 6) : $part, $total, 4);
    }

    private function metrics(object $row): array
    {
        return [
            'quantity' => bcadd((string) $row->quantity, '0', 4),
            'sales' => bcadd((string) $row->sales, '0', 6),
            'cost' => bcadd((string) $row->cost, '0', 6),
            'profit' => bcadd((string) $row->profit, '0', 6),
            'margin' => $this->ratio((string) $row->profit, (string) $row->sales, true),
            'average_profit' => $this->ratio((string) $row->profit, (string) $row->quantity),
        ];
    }

    public function totals(int $branch, array $period): array
    {
        $lines = $this->lines($branch, $period);
        $row = $this->amounts($lines)->selectRaw('COUNT(DISTINCT l.item_id) AS items')->first();

        return [...$this->metrics($row), 'items' => (int) $row->items];
    }

    private function trend(Builder $query): array
    {
        return $this->amounts($query)->addSelect('r.sales_from', 'r.sales_to')
            ->groupBy('r.sales_from', 'r.sales_to')->orderBy('r.sales_from')->orderBy('r.sales_to')->get()
            ->map(fn ($row) => ['from' => $row->sales_from, 'to' => $row->sales_to, ...$this->metrics($row)])->all();
    }

    public function dashboard(int $branch, array $period, ?array $previous): array
    {
        $totals = $this->totals($branch, $period);
        $periodReports = $this->reports($branch, $period);
        $partial = $period['from'] ? $this->reports($branch, $this->period('all'))
            ->where('r.sales_to', '>=', $period['from'])->where('r.sales_from', '<=', $period['to'])
            ->where(fn (Builder $q) => $q->where('r.sales_from', '<', $period['from'])->orWhere('r.sales_to', '>', $period['to']))->count() : 0;
        $comparison = null;
        if ($previous) {
            $prior = $this->totals($branch, $previous);
            $comparison = ['period' => $previous, 'metrics' => []];
            foreach (['quantity', 'sales', 'cost', 'profit'] as $field) {
                $delta = bcsub($totals[$field], $prior[$field], 6);
                $baseline = ltrim($prior[$field], '-');
                $comparison['metrics'][$field] = ['previous' => $prior[$field], 'change' => $delta,
                    'percent' => $this->ratio($delta, $baseline, true)];
            }
        }
        $rankings = [];
        $items = $this->items($branch, $period, ['kind' => 'sold']);
        foreach (['best_sellers' => ['quantity', 'desc'], 'best_profit' => ['profit', 'desc'], 'least_profit' => ['profit', 'asc'], 'losses' => ['profit', 'asc']] as $key => [$field, $direction]) {
            $query = clone $items;
            if ($key === 'losses') {
                $query->where('a.profit', '<', 0);
            }
            $rankings[$key] = $query->orderBy($field, $direction)->orderBy('i.id')->limit(10)->get()->map(fn ($row) => $this->itemRow($row, $totals['profit']));
        }

        return ['period' => $period, 'totals' => $totals, 'approved' => (clone $periodReports)->count(),
            'incomplete' => $this->reports($branch, $period, 'draft')->count(), 'partial' => $partial,
            'multi_day' => $periodReports->whereColumn('r.sales_from', '<>', 'r.sales_to')->count(),
            'trend' => $this->trend($this->lines($branch, $period)), 'rankings' => $rankings,
            'categories' => $this->categories($branch, $period), 'comparison' => $comparison];
    }

    public function categories(int $branch, array $period): array
    {
        $category = "COALESCE(NULLIF(TRIM(l.category_snapshot), ''), NULLIF(TRIM(i.category), ''))";
        $lines = $this->lines($branch, $period)->leftJoin('item_profit_items as i', function (JoinClause $join): void {
            $join->on('i.id', '=', 'l.item_id')->on('i.branch_id', '=', 'r.branch_id');
        });

        return $this->amounts($lines)
            ->selectRaw("$category AS category")
            ->groupByRaw($category)->orderBy('category')->get()
            ->map(fn ($row) => ['category' => $row->category, ...$this->metrics($row)])->all();
    }

    public function items(int $branch, array $period, array $filters): Builder
    {
        $aggregate = $this->amounts($this->lines($branch, $period))->addSelect('l.item_id')->groupBy('l.item_id');
        $query = $this->table('item_profit_items as i')->where('i.branch_id', $branch)
            ->leftJoinSub($aggregate, 'a', 'a.item_id', '=', 'i.id')
            ->select('i.uuid', 'i.name', 'i.category')
            ->selectRaw('COALESCE(a.quantity, 0) AS quantity, COALESCE(a.sales, 0) AS sales,
                COALESCE(a.cost, 0) AS cost, COALESCE(a.profit, 0) AS profit,
                TRUNCATE(a.profit * 100 / NULLIF(a.sales, 0), 4) AS margin,
                TRUNCATE(a.profit / NULLIF(a.quantity, 0), 4) AS average_profit');
        if (($filters['q'] ?? '') !== '') {
            $query->where('i.name', 'like', '%'.$filters['q'].'%');
        }
        if (array_key_exists('category', $filters) && $filters['category'] !== null) {
            $query->where('i.category', $filters['category']);
        }
        match ($filters['kind'] ?? 'all') {
            'sold' => $query->whereNotNull('a.item_id'),
            'unsold' => $query->whereNull('a.item_id'),
            'loss' => $query->where('a.profit', '<', 0),
            default => null,
        };

        return $query;
    }

    private function itemRow(object $row, string $profit): array
    {
        return ['uuid' => $row->uuid, 'name' => $row->name, 'category' => $row->category ?: null, ...$this->metrics($row),
            'contribution' => bccomp($profit, '0', 6) > 0 ? $this->ratio((string) $row->profit, $profit, true) : null];
    }

    private function sortedItems(Builder $query, array $filters): Builder
    {
        $sort = $filters['sort'] ?? 'profit';
        if (in_array($sort, ['margin', 'average_profit'], true)) {
            $operand = $sort === 'margin' ? 'a.sales' : 'a.quantity';
            $query->orderByRaw("($operand IS NULL OR $operand = 0)");
        }

        return $query->orderBy($sort === 'contribution' ? 'profit' : $sort, $filters['direction'] ?? 'desc')->orderBy('i.id');
    }

    public function analysis(int $branch, array $period, array $filters): array
    {
        $query = $this->items($branch, $period, $filters);
        $totals = $this->totals($branch, $period);
        $categoryOptions = $this->table('item_profit_items')->where('branch_id', $branch)->distinct()->orderBy('category')->pluck('category');
        $rows = $this->sortedItems($query, $filters)->paginate(25)->through(fn ($row) => $this->itemRow($row, $totals['profit']));

        return ['period' => $period, 'rows' => $rows, 'categories' => $categoryOptions, 'totals' => $totals];
    }

    private function reportRows(Builder $query): Builder
    {
        return $this->amounts($query)->addSelect('r.uuid', 'r.sales_from', 'r.sales_to', 'r.source', 'r.external_reference')
            ->groupBy('r.id', 'r.uuid', 'r.sales_from', 'r.sales_to', 'r.source', 'r.external_reference')
            ->orderByDesc('r.sales_from')->orderByDesc('r.id');
    }

    public function detail(User $actor, int $branch, string $uuid, array $period): array
    {
        $item = $this->table('item_profit_items')->where('branch_id', $branch)->where('uuid', $uuid)->firstOrFail();
        $lines = $this->lines($branch, $period)->where('l.item_id', $item->id);
        $totals = $this->metrics($this->amounts(clone $lines)->first());
        $history = $this->catalog->history($actor, $uuid);
        $current = [];
        foreach (['sale_price' => 'item_profit_sale_prices', 'production_cost' => 'item_profit_production_costs'] as $key => $table) {
            $current[$key] = $this->table($table)->where('item_id', $item->id)->whereNull('effective_until')->value('amount');
        }

        return ['period' => $period, 'item' => ['uuid' => $uuid, 'name' => $item->name, 'category' => $item->category],
            'totals' => $totals, 'current' => $current, 'history' => $history,
            'historical_sale_price' => $this->ratio($totals['sales'], $totals['quantity']),
            'historical_production_cost' => $this->ratio($totals['cost'], $totals['quantity']),
            'trend' => $this->trend(clone $lines),
            'reports' => $this->reportRows($lines)->paginate(20)->through(fn ($row) => [
                'uuid' => $row->uuid, 'from' => $row->sales_from, 'to' => $row->sales_to,
                'reference' => $row->external_reference ?: $row->source, ...$this->metrics($row),
            ])];
    }

    public function exportRows(int $branch, array $period, array $filters): Builder
    {
        if ($filters['export'] === 'reports') {
            return $this->reportRows($this->lines($branch, $period));
        }

        return $this->sortedItems($this->items($branch, $period, $filters), $filters);
    }
}
