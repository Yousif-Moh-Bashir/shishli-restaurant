<?php

namespace App\Services\Finance;

use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Normalizer;

class ItemProfitCatalog
{
    private const AMOUNTS = [
        'sale_price' => 'item_profit_sale_prices',
        'production_cost' => 'item_profit_production_costs',
    ];

    public function __construct(private FinanceAccess $access) {}

    private function db(): ConnectionInterface
    {
        return DB::connection('item_profits');
    }

    private function restaurantCategories(): Builder
    {
        $schema = DB::connection()->getDatabaseName();

        return $this->db()->table($schema.'.categories')->whereNull('deleted_at');
    }

    public function categories(User $actor, string $branchUuid): array
    {
        $branch = $this->access->branch($actor, $branchUuid);
        $restaurant = $this->restaurantCategories()->orderBy('sort_order')->orderBy('name')->pluck('name')->uniqueStrict()->values();
        $legacy = $this->db()->table('item_profit_items')->where('branch_id', $branch->id)
            ->where('category', '<>', '')->orderBy('category')->pluck('category')->uniqueStrict()
            ->reject(fn (string $name) => $restaurant->containsStrict($name))->values();

        return ['restaurant' => $restaurant, 'legacy' => $legacy];
    }

    public function index(Request $request, array $filters): mixed
    {
        $db = $this->db();
        $branch = $this->access->branch($request->user(), $filters['branch_uuid']);
        $query = $db->table('item_profit_items as items')->where('items.branch_id', $branch->id);
        foreach (self::AMOUNTS as $field => $table) {
            $query->join("$table as $field", function ($join) use ($field): void {
                $join->on("$field.item_id", '=', 'items.id')->whereNull("$field.effective_until");
            });
        }
        if (! empty($filters['q'])) {
            $term = '%'.$filters['q'].'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('items.name', 'like', $term)->orWhere('items.category', 'like', $term)
                    ->orWhereExists(fn (Builder $aliases) => $aliases->from('item_profit_item_aliases')
                        ->whereColumn('item_id', 'items.id')->where('is_active', true)->where('name', 'like', $term));
            });
        }
        if ($filters['uncategorized'] ?? false) {
            $query->where('items.category', '');
        } elseif (isset($filters['category'])) {
            $query->where('items.category', $filters['category']);
        }
        if (! empty($filters['status'])) {
            $query->where('items.is_active', $filters['status'] === 'active');
        }
        $sort = match ($filters['sort'] ?? 'name') {
            'updated_at' => 'items.updated_at',
            'sale_price' => 'sale_price.amount',
            'production_cost' => 'production_cost.amount',
            default => 'items.name',
        };
        $items = $query->select('items.*', 'sale_price.amount as sale_price', 'production_cost.amount as production_cost')
            ->orderBy($sort, $filters['direction'] ?? 'asc')->orderBy('items.id')->paginate(25);
        $aliases = $db->table('item_profit_item_aliases')->whereIn('item_id', $items->pluck('id'))
            ->where('is_primary', false)->where('is_active', true)->orderBy('id')->get()->groupBy('item_id');

        return $items->through(fn ($item) => $this->present($item, $aliases->get($item->id, collect())->pluck('name')->all()));
    }

    public function history(User $actor, string $uuid): array
    {
        $item = $this->find($actor, $uuid)->firstOrFail();
        $history = [];
        foreach (self::AMOUNTS as $field => $table) {
            $history[$field] = $this->db()->table($table)->where('item_id', $item->id)
                ->orderByDesc('effective_from')->paginate(20, ['amount', 'effective_from', 'effective_until', 'reason'], $field.'_page');
        }

        return $history;
    }

    public function save(User $actor, array $data, ?string $uuid = null): array
    {
        $db = $this->db();
        try {
            return $db->transaction(function () use ($db, $actor, $data, $uuid): array {
                $item = $uuid ? $this->find($actor, $uuid)->lockForUpdate()->firstOrFail() : null;
                abort_if($item && $item->version !== (int) $data['version'], 409, 'تغيّر الصنف. أعد تحميل القائمة.');
                $branchId = $item->branch_id ?? $this->access->branch($actor, $data['branch_uuid'])->id;
                $db->table('item_profit_report_locks')->upsert([['branch_id' => $branchId]], ['branch_id'], ['branch_id']);
                $time = now('UTC')->format('Y-m-d H:i:s.u');
                $category = array_key_exists('category', $data) ? ($data['category'] ?? '') : ($item->category ?? '');
                if ($category !== '' && $category !== ($item->category ?? '')
                    && ! $this->restaurantCategories()->where('name', $category)->pluck('name')->containsStrict($category)) {
                    throw ValidationException::withMessages(['category' => 'اختر تصنيفًا موجودًا في المطعم أو الخيار بدون تصنيف.']);
                }
                $values = [
                    'name' => $data['name'], 'category' => $category, 'is_active' => $data['is_active'],
                    'updated_at' => $time, 'version' => ($item->version ?? 0) + 1,
                ];
                $uuid ??= (string) Str::uuid();
                $id = $item->id ?? $db->table('item_profit_items')->insertGetId([
                    ...$values, 'uuid' => $uuid, 'branch_id' => $branchId, 'created_at' => $time,
                ]);
                if ($item) {
                    $db->table('item_profit_items')->where('id', $id)->update($values);
                }
                $aliases = $this->saveAliases($id, $branchId, $data['name'], $data['aliases'] ?? null, $item?->name);
                foreach (self::AMOUNTS as $field => $table) {
                    $amount = Money::decimal(Money::cents($data[$field]));
                    $current = $db->table($table)->where('item_id', $id)->whereNull('effective_until')->first();
                    if (! $current || Money::cents($current->amount) !== Money::cents($amount)) {
                        if ($current) {
                            abort_unless($time > $current->effective_from, 409, 'أعد المحاولة لتسجيل وقت سريان أحدث.');
                            $db->table($table)->where('id', $current->id)->update(['effective_until' => $time]);
                        }
                        $db->table($table)->insert(['item_id' => $id, 'amount' => $amount, 'effective_from' => $time,
                            'changed_by' => $actor->id, 'reason' => $data['reason'] ?? null]);
                    }
                    $values[$field] = $amount;
                }

                return $this->present((object) [...$values, 'uuid' => $uuid], $aliases);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['aliases' => 'اسم الصنف أو أحد أسمائه البديلة مسجل في الفرع.']);
        }
    }

    private function find(User $actor, string $uuid): Builder
    {
        return $this->db()->table('item_profit_items')->where('uuid', $uuid)
            ->whereIn('branch_id', $this->access->branches($actor)->pluck('id'));
    }

    public static function normalizeName(string $name): string
    {
        $name = Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
        $name = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $name);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي']))));
    }

    private function saveAliases(int $itemId, int $branchId, string $name, ?array $aliases, ?string $previousName): array
    {
        $db = $this->db();
        $query = $db->table('item_profit_item_aliases')->where('item_id', $itemId);
        $previous = (clone $query)->where('is_active', true)->where('is_primary', false)->orderBy('id')->pluck('name')->all();
        if ($aliases === null && $name === $previousName) {
            return $previous;
        }

        $aliases ??= $previous;
        $names = [$name];
        // Previously saved spellings take precedence because imports try exact matches first.
        $retained = array_intersect($aliases, $previous);
        $keys = array_fill_keys(array_map(self::normalizeName(...), [$name, ...$retained]), true);
        foreach ($aliases as $alias) {
            $key = self::normalizeName($alias);
            if (! isset($keys[$key]) || (in_array($alias, $retained, true) && ! in_array($alias, $names, true))) {
                $names[] = $alias;
            }
            $keys[$key] = true;
        }

        $previousKeys = array_map(self::normalizeName(...), $previousName === null ? [] : [$previousName, ...$previous]);
        $newKeys = array_diff_key($keys, array_fill_keys($previousKeys, true));
        if ($newKeys !== []) {
            $otherItems = $db->table('item_profit_items')->where('branch_id', $branchId)->where('id', '<>', $itemId)->select('name');
            $otherAliases = $db->table('item_profit_item_aliases')->where('branch_id', $branchId)
                ->where('item_id', '<>', $itemId)->where('is_active', true)->select('name');
            foreach ($otherItems->unionAll($otherAliases)->cursor() as $other) {
                if (isset($newKeys[self::normalizeName($other->name)])) {
                    throw ValidationException::withMessages(['aliases' => 'اسم الصنف أو أحد أسمائه البديلة مسجل في الفرع.']);
                }
            }
        }

        $query->update(['is_active' => false]);
        $saved = [];
        foreach ($names as $index => $alias) {
            $normalized = mb_strtolower(preg_replace('/\s+/u', ' ', trim(Normalizer::normalize($alias, Normalizer::FORM_KC) ?: $alias)));
            $key = hash('sha256', $normalized);
            if (isset($saved[$key])) {
                continue;
            }
            $saved[$key] = $alias;
            $db->table('item_profit_item_aliases')->updateOrInsert(
                ['item_id' => $itemId, 'branch_id' => $branchId, 'match_key' => $key],
                ['name' => $alias, 'is_primary' => $index === 0, 'is_active' => true],
            );
        }

        return array_slice(array_values($saved), 1);
    }

    private function present(object $item, array $aliases): array
    {
        $price = Money::cents($item->sale_price);
        $profit = $price - Money::cents($item->production_cost);
        $margin = $price === 0 ? null : Money::decimal(($profit < 0 ? -1 : 1) * intdiv(abs($profit) * 10000 + intdiv($price, 2), $price));

        return [
            'uuid' => $item->uuid, 'name' => $item->name, 'category' => $item->category,
            'aliases' => $aliases, 'is_active' => (bool) $item->is_active, 'version' => $item->version,
            'sale_price' => $item->sale_price, 'production_cost' => $item->production_cost,
            'unit_profit' => Money::decimal($profit), 'margin' => $margin, 'updated_at' => $item->updated_at,
        ];
    }
}
