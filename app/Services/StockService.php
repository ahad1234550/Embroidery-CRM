<?php

namespace App\Services;

use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Core\Num;
use App\Core\StockLedger;
use App\Support\DataVersion;
use App\Support\Like;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Embroidery stock (rules S1–S9): items, stock added with its price, and stock given.
 * Totals, pending stock and the price of stock given (oldest stock first) are always computed.
 */
final class StockService
{
    /** At most 1,000,000.00 per quantity and per price keeps every total inside exact whole-number arithmetic (as W6). */
    public const MAX_X100 = 100000000;

    // ------------------------------------------------------------ reading

    /** For the Manage items screen. */
    public function list(bool $includeInactive = false, ?string $search = null, int $perPage = 50): LengthAwarePaginator
    {
        return DB::table('stock_items')->when(! $includeInactive, fn ($q) => $q->where('is_active', 1))
            ->when(trim((string) $search) !== '', fn ($q) => $q->where('name', 'like', Like::contains($search)))
            ->orderBy('name')->paginate($perPage)->withQueryString();
    }

    public function item(int $id): ?object
    {
        return DB::table('stock_items')->find($id);
    }

    /**
     * Items with the quantity added, given and pending at the end of a date (default: now). No prices.
     * An inactive item is listed only while some of it is left.
     *
     * @return Collection<int, object>
     */
    public function pending(?string $date = null): Collection
    {
        $sum = fn (string $table, string $column) => DB::table($table)->when($date, fn ($q) => $q->where($column, '<=', $date))->groupBy('item_id')
            ->selectRaw('item_id, SUM(quantity_x100) AS quantity');

        return DB::table('stock_items as i')->leftJoinSub($sum('stock_purchases', 'purchase_date'), 'p', 'p.item_id', '=', 'i.id')
            ->leftJoinSub($sum('stock_issues', 'issue_date'), 'g', 'g.item_id', '=', 'i.id')->orderBy('i.name')
            ->selectRaw('i.id, i.name, i.is_active, COALESCE(p.quantity, 0) AS added, COALESCE(g.quantity, 0) AS given')->get()
            ->each(function ($i) {
                $i->id = (int) $i->id;
                $i->added = (int) $i->added;
                $i->given = (int) $i->given;
                $i->pending = $i->added - $i->given;
            })->filter(fn ($i) => $i->is_active || $i->pending !== 0)->values();
    }

    public function purchase(int $id): ?object
    {
        return DB::table('stock_purchases as p')->join('stock_items as i', 'i.id', '=', 'p.item_id')->where('p.id', $id)
            ->first(['p.*', 'p.purchase_date as date', 'i.name as item']);
    }

    public function issue(int $id): ?object
    {
        return DB::table('stock_issues as g')->join('stock_items as i', 'i.id', '=', 'g.item_id')->where('g.id', $id)
            ->first(['g.*', 'g.issue_date as date', 'i.name as item']);
    }

    /** Stock added in a period, in the order it was entered, with the total price of each row. */
    public function purchases(string $from, string $to): Collection
    {
        return DB::table('stock_purchases as p')->join('stock_items as i', 'i.id', '=', 'p.item_id')->whereBetween('p.purchase_date', [$from, $to])
            ->orderBy('p.purchase_date')->orderBy('p.id')->get(['p.*', 'p.purchase_date as date', 'i.name as item'])
            ->each(fn ($p) => $p->total = StockLedger::total([[(int) $p->quantity_x100, (int) $p->price_paisa]]));
    }

    /**
     * Stock given in a period, oldest first, each row with its price: the stock added first is given first (rule S4).
     * Three queries, however many items there are.
     *
     * @return Collection<int, object> rows with parts (list of [quantity, price]) and total (paisa)
     */
    public function issues(string $from, string $to): Collection
    {
        return DB::transaction(function () use ($from, $to) {   // one consistent view of the data
            $rows = DB::table('stock_issues as g')->join('stock_items as i', 'i.id', '=', 'g.item_id')->whereBetween('g.issue_date', [$from, $to])
                ->orderBy('g.issue_date')->orderBy('g.id')->get(['g.*', 'g.issue_date as date', 'i.name as item']);
            $items = $rows->pluck('item_id')->unique()->values();
            $before = DB::table('stock_issues')->whereIn('item_id', $items)->where('issue_date', '<', $from)->groupBy('item_id')
                ->selectRaw('item_id, SUM(quantity_x100) AS quantity')->pluck('quantity', 'item_id');
            $added = DB::table('stock_purchases')->whereIn('item_id', $items)->where('purchase_date', '<=', $to)->orderBy('purchase_date')->orderBy('id')
                ->get(['item_id', 'quantity_x100', 'price_paisa'])->groupBy('item_id');
            foreach ($rows->groupBy('item_id') as $itemId => $given) {
                $layers = $added->get($itemId, collect())->map(fn ($p) => [(int) $p->quantity_x100, (int) $p->price_paisa])->all();
                $parts = StockLedger::priceParts($layers, (int) ($before[$itemId] ?? 0), $given->map(fn ($g) => (int) $g->quantity_x100)->all());
                foreach ($given->values() as $n => $g) {
                    $g->parts = $parts[$n];
                    $g->total = StockLedger::total($parts[$n]);
                }
            }

            return $rows;
        });
    }

    /** "10.00", or "20 × 10.00 + 5 × 20.00" when the quantity was bought at more than one price. */
    public static function priceText(array $parts): string
    {
        return count($parts) === 1 ? Num::points($parts[0][1]) : implode(' + ', array_map(fn ($p) => Num::quantity($p[0]).' × '.Num::points($p[1]), $parts));
    }

    // ------------------------------------------------------------ items

    public function saveItem(?int $id, string $name, bool $active): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new BusinessRuleException('Enter the item name.');
        }
        $values = ['name' => $name, 'is_active' => $active, 'updated_at' => Dates::now()];
        try {
            return DataVersion::save(function () use ($id, $name, $active, $values) {
                if ($id === null) {
                    $id = DB::table('stock_items')->insertGetId($values + ['created_at' => Dates::now()]);
                    Audit::log('Create', 'StockItem', $id, $name);

                    return $id;
                }
                $this->lockItems([$id]);
                DB::table('stock_items')->where('id', $id)->update($values);
                Audit::log($active ? 'Update' : 'Update (inactive)', 'StockItem', $id, $name);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException("Item '$name' already exists.");
        }
    }

    // ------------------------------------------------------------ stock added

    /**
     * Adds several items bought on one date; all are saved or none.
     *
     * @param  list<array{int, int, int}>  $lines  [item id, quantity, price of one unit]
     * @return int total price in paisa
     */
    public function addPurchases(string $date, array $lines): int
    {
        $this->checkLines($lines);

        return DataVersion::save(function () use ($date, $lines) {
            $items = $this->lockItems(array_column($lines, 0), mustBeActive: true);
            $total = 0;
            foreach ($lines as [$itemId, $quantity, $price]) {
                $this->checkEntry($quantity, $date, $price);
                $id = DB::table('stock_purchases')->insertGetId(['item_id' => $itemId, 'quantity_x100' => $quantity, 'price_paisa' => $price, 'purchase_date' => $date,
                    'user_name' => Audit::userName(), 'created_at' => Dates::now(), 'updated_at' => Dates::now()]);
                Audit::log('Create', 'StockAdded', $id, "{$items[$itemId]->name}: added ".Num::quantity($quantity).' at '.Num::rupees($price)." on $date");
                $total += StockLedger::total([[$quantity, $price]]);
            }

            return $total;
        });
    }

    /** Corrects an entry. Its item never changes. */
    public function updatePurchase(int $id, int $quantity, int $price, string $date): void
    {
        $this->checkEntry($quantity, $date, $price);
        DataVersion::save(function () use ($id, $quantity, $price, $date) {
            [$item, $old] = $this->lockEntry('stock_purchases', $id);
            $this->requireCovered($item, $id, [$date => $quantity]);
            DB::table('stock_purchases')->where('id', $id)->update(['quantity_x100' => $quantity, 'price_paisa' => $price, 'purchase_date' => $date, 'updated_at' => Dates::now()]);
            Audit::log('Update', 'StockAdded', $id, "{$item->name}: added ".Num::quantity($quantity).' at '.Num::rupees($price)." on $date (before: ".
                Num::quantity((int) $old->quantity_x100).' at '.Num::rupees((int) $old->price_paisa)." on {$old->purchase_date})");
        });
    }

    public function deletePurchase(int $id): void
    {
        DataVersion::save(function () use ($id) {
            [$item, $old] = $this->lockEntry('stock_purchases', $id);
            $this->requireCovered($item, $id, []);
            DB::table('stock_purchases')->where('id', $id)->delete();
            Audit::log('Delete', 'StockAdded', $id, "{$item->name}: ".Num::quantity((int) $old->quantity_x100).' at '.Num::rupees((int) $old->price_paisa)." added on {$old->purchase_date} removed");
        });
    }

    // ------------------------------------------------------------ stock given

    /**
     * Gives several items on one date; all are saved or none. Never more than was in stock on that date (rule S3).
     *
     * @param  list<array{int, int}>  $lines  [item id, quantity]
     */
    public function addIssues(string $date, array $lines): void
    {
        $this->checkLines($lines);
        DataVersion::save(function () use ($date, $lines) {
            $items = $this->lockItems(array_column($lines, 0), mustBeActive: true);
            foreach ($lines as [$itemId, $quantity]) {
                $this->checkEntry($quantity, $date);
                $this->requireAvailable($items[$itemId], $quantity, $date);
                $id = DB::table('stock_issues')->insertGetId(['item_id' => $itemId, 'quantity_x100' => $quantity, 'issue_date' => $date,
                    'user_name' => Audit::userName(), 'created_at' => Dates::now(), 'updated_at' => Dates::now()]);
                Audit::log('Create', 'StockGiven', $id, "{$items[$itemId]->name}: gave ".Num::quantity($quantity)." on $date");
            }
        });
    }

    public function updateIssue(int $id, int $quantity, string $date): void
    {
        $this->checkEntry($quantity, $date);
        DataVersion::save(function () use ($id, $quantity, $date) {
            [$item, $old] = $this->lockEntry('stock_issues', $id);
            $this->requireAvailable($item, $quantity, $date, $id);
            DB::table('stock_issues')->where('id', $id)->update(['quantity_x100' => $quantity, 'issue_date' => $date, 'updated_at' => Dates::now()]);
            Audit::log('Update', 'StockGiven', $id, "{$item->name}: gave ".Num::quantity($quantity)." on $date (before: ".Num::quantity((int) $old->quantity_x100)." on {$old->issue_date})");
        });
    }

    public function deleteIssue(int $id): void
    {
        DataVersion::save(function () use ($id) {
            [$item, $old] = $this->lockEntry('stock_issues', $id);
            DB::table('stock_issues')->where('id', $id)->delete();
            Audit::log('Delete', 'StockGiven', $id, "{$item->name}: ".Num::quantity((int) $old->quantity_x100)." given on {$old->issue_date} removed");
        });
    }

    // ------------------------------------------------------------ helpers

    private function checkLines(array $lines): void
    {
        if ($lines === []) {
            throw new BusinessRuleException('Enter at least one item.');
        }
    }

    private function checkEntry(int $quantity, string $date, ?int $price = null): void
    {
        if ($quantity <= 0 || $quantity > self::MAX_X100) {
            throw new BusinessRuleException('Quantity must be greater than zero and at most '.Num::quantity(self::MAX_X100).'.');
        }
        if ($price !== null && ($price <= 0 || $price > self::MAX_X100)) {
            throw new BusinessRuleException('Price must be greater than zero and at most '.Num::rupees(self::MAX_X100).'.');
        }
        if ($date > Dates::today()) {
            throw new BusinessRuleException('The date cannot be in the future.');
        }
    }

    /**
     * Locking the items (in id order) makes two simultaneous entries wait for each other, so the same stock cannot be given twice.
     *
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    private function lockItems(array $ids, bool $mustBeActive = false): array
    {
        $ids = array_values(array_unique($ids));
        $items = DB::table('stock_items')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
        if (count($items) !== count($ids)) {
            throw new BusinessRuleException('Choose the item.');
        }
        foreach ($items as $item) {
            if ($mustBeActive && ! $item->is_active) {
                throw new BusinessRuleException("Item {$item->name} is inactive. Make it active first.");
            }
        }

        return $items;
    }

    /** @return array{object, object} the locked item and the entry */
    private function lockEntry(string $table, int $id): array
    {
        $gone = fn () => new BusinessRuleException('This stock entry no longer exists.');
        $itemId = (int) (DB::table($table)->where('id', $id)->value('item_id') ?? throw $gone());
        $item = $this->lockItems([$itemId])[$itemId];

        return [$item, DB::table($table)->where('id', $id)->lockForUpdate()->first() ?? throw $gone()];
    }

    private function requireAvailable(object $item, int $quantity, string $date, ?int $exceptIssue = null): void
    {
        $available = StockLedger::available($this->perDate('stock_purchases', 'purchase_date', $item->id), $this->perDate('stock_issues', 'issue_date', $item->id, $exceptIssue), $date);
        if ($quantity > $available) {
            throw new BusinessRuleException('Not enough stock: only '.Num::quantity($available)." of {$item->name} can be given on ".Dates::show($date).'.');
        }
    }

    /** Refuses a correction of stock added that would leave stock given which was never there. */
    private function requireCovered(object $item, int $purchaseId, array $replacement): void
    {
        $added = $this->perDate('stock_purchases', 'purchase_date', $item->id, $purchaseId);
        foreach ($replacement as $date => $quantity) {
            $added[$date] = ($added[$date] ?? 0) + $quantity;
        }
        $short = StockLedger::firstShortage($added, $this->perDate('stock_issues', 'issue_date', $item->id));
        if ($short !== null) {
            throw new BusinessRuleException("This entry cannot be changed like that: more {$item->name} would have been given by ".Dates::show($short).' than was in stock. Correct the stock given first.');
        }
    }

    /** @return array<string, int> date => total quantity of one item, read with a lock so it is up to date */
    private function perDate(string $table, string $dateColumn, int $itemId, ?int $exceptId = null): array
    {
        return DB::table($table)->where('item_id', $itemId)->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->groupBy($dateColumn)->sharedLock()
            ->selectRaw("$dateColumn AS date, SUM(quantity_x100) AS quantity")->pluck('quantity', 'date')->map(fn ($q) => (int) $q)->all();
    }
}
