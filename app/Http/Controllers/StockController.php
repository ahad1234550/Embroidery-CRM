<?php

namespace App\Http\Controllers;

use App\Core\BusinessRuleException;
use App\Core\Num;
use App\Core\WeekPeriod;
use App\Services\StockService;
use Illuminate\Http\Request;

/** Embroidery stock: items, stock added with its price, stock given, pending stock. Corrections are for administrators (routes). */
class StockController extends Controller
{
    /** Most lines one form may contain; the same number is used by the "Add another item" button. */
    public const MAX_LINES = 50;

    public function __construct(private readonly StockService $stock) {}

    /** Pending stock, and everything added and given in one week. */
    public function index(Request $request)
    {
        $date = $this->filterDate($request);
        $week = WeekPeriod::forStock($date);

        return view('stock.index', ['pending' => $this->stock->pending(), 'date' => $date, 'week' => $week,
            'purchases' => $this->stock->purchases($week->start, $week->end()), 'issues' => $this->stock->issues($week->start, $week->end())]);
    }

    // ------------------------------------------------------------ items

    public function items(Request $request)
    {
        $search = $request->string('q')->limit(100, '')->toString();
        $inactive = $request->boolean('inactive');

        return view('stock.items', ['items' => $this->stock->list($inactive, $search), 'search' => $search, 'inactive' => $inactive]);
    }

    public function createItem()
    {
        return view('stock.item', ['item' => null]);
    }

    public function editItem(int $id)
    {
        return view('stock.item', ['item' => $this->stock->item($id) ?? abort(404)]);
    }

    public function storeItem(Request $request)
    {
        return $this->saveItem($request, null);
    }

    public function updateItem(Request $request, int $id)
    {
        return $this->saveItem($request, $id);
    }

    private function saveItem(Request $request, ?int $id)
    {
        $data = $request->validate(['name' => 'required|string|max:100'], ['name.required' => 'Enter the item name.']);
        $this->stock->saveItem($id, $data['name'], $request->boolean('is_active'));

        return redirect()->route('stock.items')->with('success', 'Item '.trim($data['name']).' saved.');
    }

    // ------------------------------------------------------------ stock added

    public function addForm(Request $request)
    {
        $date = $this->filterDate($request);

        return view('stock.add', ['date' => $date, 'items' => $this->stock->pending()->where('is_active', 1), 'saved' => $this->stock->purchases($date, $date)]);
    }

    public function add(Request $request)
    {
        $date = $this->requireDate($request, 'date', 'Date');
        $lines = $this->lines($request, withPrice: true);
        $total = $this->stock->addPurchases($date, $lines);

        return redirect()->route('stock.add', ['date' => $date])->with('success', count($lines).' item(s) added to the stock. Total '.Num::rupees($total).'.');
    }

    public function editPurchase(int $id)
    {
        return view('stock.entry', ['kind' => 'purchase', 'entry' => $this->stock->purchase($id) ?? abort(404)]);
    }

    public function updatePurchase(Request $request, int $id)
    {
        $date = $this->requireDate($request, 'date', 'Date');
        $this->stock->updatePurchase($id, Num::requireHundredths($request->input('quantity'), 'Quantity'), Num::requireHundredths($request->input('price'), 'Price'), $date);

        return redirect()->route('stock.index', ['date' => $date])->with('success', 'Entry saved.');
    }

    public function deletePurchase(int $id)
    {
        $this->stock->deletePurchase($id);

        return redirect()->route('stock.index')->with('success', 'Entry deleted.');
    }

    // ------------------------------------------------------------ stock given

    public function giveForm(Request $request)
    {
        return view('stock.give', ['date' => $this->filterDate($request), 'items' => $this->stock->pending()->where('is_active', 1)->where('pending', '>', 0)]);
    }

    public function give(Request $request)
    {
        $date = $this->requireDate($request, 'date', 'Date');
        $lines = $this->lines($request, withPrice: false);
        $this->stock->addIssues($date, $lines);

        return redirect()->route('stock.index', ['date' => $date])->with('success', count($lines).' item(s) given.');
    }

    public function editIssue(int $id)
    {
        return view('stock.entry', ['kind' => 'issue', 'entry' => $this->stock->issue($id) ?? abort(404)]);
    }

    public function updateIssue(Request $request, int $id)
    {
        $date = $this->requireDate($request, 'date', 'Date');
        $this->stock->updateIssue($id, Num::requireHundredths($request->input('quantity'), 'Quantity'), $date);

        return redirect()->route('stock.index', ['date' => $date])->with('success', 'Entry saved.');
    }

    public function deleteIssue(int $id)
    {
        $this->stock->deleteIssue($id);

        return redirect()->route('stock.index')->with('success', 'Entry deleted. The quantity is pending stock again.');
    }

    /** Reads item_1, quantity_1, price_1, item_2, … Lines left completely empty are skipped. */
    private function lines(Request $request, bool $withPrice): array
    {
        $lines = $errors = [];
        for ($i = 1; $i <= self::MAX_LINES; $i++) {
            if (! $request->filled("item_$i") && ! $request->filled("quantity_$i") && ! ($withPrice && $request->filled("price_$i"))) {
                continue;
            }
            try {
                $line = [$this->id($request, "item_$i") ?: throw new BusinessRuleException("Line $i: choose the item.")];
                $line[] = Num::requireHundredths($request->input("quantity_$i"), "Line $i, quantity");
                if ($withPrice) {
                    $line[] = Num::requireHundredths($request->input("price_$i"), "Line $i, price");
                }
                $lines[] = $line;
            } catch (BusinessRuleException $e) {
                array_push($errors, ...$e->messages);
            }
        }
        if ($errors !== []) {
            throw new BusinessRuleException($errors);
        }

        return $lines;
    }
}
