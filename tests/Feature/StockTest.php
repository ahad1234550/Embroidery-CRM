<?php

namespace Tests\Feature;

use App\Core\StockLedger;
use App\Models\User;
use App\Services\CsvExporter;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Embroidery stock, rules S1–S9. Today is Monday 07-Dec-2026; its stock week is Sun 06-Dec to Sat 12-Dec. */
class StockTest extends TestCase
{
    use RefreshDatabase;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stock = app(StockService::class);
    }

    private function item(string $name, bool $active = true): int
    {
        return $this->stock->saveItem(null, $name, $active);
    }

    private function left(int $item, ?string $date = null): int
    {
        return $this->stock->pending($date)->firstWhere('id', $item)->pending;
    }

    public function test_ledger_never_lets_any_date_go_below_zero(): void
    {
        $in = ['2026-12-01' => 1000, '2026-12-05' => 500];
        $out = ['2026-12-03' => 400, '2026-12-06' => 900];
        $this->assertSame(['2026-12-01' => 1000, '2026-12-03' => 600, '2026-12-05' => 1100, '2026-12-06' => 200], StockLedger::balances($in, $out));
        $this->assertSame(0, StockLedger::available($in, $out, '2026-11-30'));      // before the first stock
        $this->assertSame(200, StockLedger::available($in, $out, '2026-12-01'));    // 1000 were there, but later entries need 800 of them
        $this->assertSame(200, StockLedger::available($in, $out, '2026-12-09'));
        $this->assertSame(0, StockLedger::available([], [], '2026-12-09'));
        $this->assertNull(StockLedger::firstShortage($in, $out));
        $this->assertSame('2026-12-06', StockLedger::firstShortage(['2026-12-01' => 1000], $out));
    }

    public function test_oldest_stock_is_priced_first(): void
    {
        $added = [[2000, 1000], [1000, 2000], [500, 2000]];     // 20 at Rs. 10, 10 at Rs. 20, 5 more at Rs. 20
        $this->assertSame([[[1500, 1000]], [[500, 1000], [500, 2000]], [[1000, 2000]]], StockLedger::priceParts($added, 0, [1500, 1000, 1000]));
        $this->assertSame([[[500, 1000], [100, 2000]]], StockLedger::priceParts($added, 1500, [600]));   // 15 went out in earlier weeks
        $this->assertSame([[[100, 2000]]], StockLedger::priceParts($added, 2000, [100]));                 // exactly at the border
        $this->assertSame([], StockLedger::priceParts($added, 0, []));
        $this->assertSame(30000, StockLedger::total([[2000, 1000], [500, 2000]]));
        $this->assertSame(138125, StockLedger::total([[1250, 11050]]));     // 12.50 × 110.50 = 1,381.25
        $this->assertSame(11, StockLedger::total([[33, 33]]));              // 0.33 × 0.33 = 0.1089
    }

    /** The owner's own example: 20 Black at Rs. 10, two days later 10 more at Rs. 20. */
    public function test_owner_example_black(): void
    {
        $black = $this->item('Black');
        $this->stock->addPurchases('2026-12-04', [[$black, 2000, 1000]]);
        $this->stock->addPurchases('2026-12-06', [[$black, 1000, 2000]]);
        $this->stock->addIssues(self::MON, [[$black, 2500]]);
        $r = $this->reports->make('stock', self::MON, self::MON);
        $this->assertSame([['07-Dec-2026', 'Black', '25', '20 × 10.00 + 5 × 20.00', '300.00'], ['TOTAL', '', '', '', '300.00']], $r->rows);
        $this->assertSame([['Black', '5']], $r->sections[0]->rows);
        $this->assertSame(['Item', 'Pending stock'], $r->sections[0]->columns);      // no prices
    }

    public function test_added_together_or_not_at_all(): void
    {
        [$red, $white, $old] = [$this->item('Red'), $this->item('White'), $this->item('Old', false)];
        $this->assertSame(1016500, $this->stock->addPurchases('2026-12-05', [[$red, 5000, 12000], [$white, 3000, 11050], [$red, 1000, 8500]]));
        $this->assertSame([600000, 331500, 85000], $this->stock->purchases('2026-12-05', '2026-12-05')->pluck('total')->all());
        $this->assertSame([6000, 3000], [$this->left($red), $this->left($white)]);

        $bad = fn (array $lines, string $why, string $date = self::MON) => $this->refused(fn () => $this->stock->addPurchases($date, $lines), $why);
        $bad([[$red, 100, 100], [$white, 0, 100]], 'Quantity must be greater than zero');
        $bad([[$red, 100, 100], [$white, 100, 0]], 'Price must be greater than zero');
        $bad([[$red, 100, StockService::MAX_X100 + 1]], 'at most Rs. 1,000,000.00');
        $bad([[$red, StockService::MAX_X100 + 1, 1]], 'at most 1,000,000.');
        $bad([[$red, 100, 100], [$old, 100, 100]], 'Old is inactive');
        $bad([[$red, 100, 100], [999, 100, 100]], 'Choose the item');
        $bad([[$red, 100, 100]], 'cannot be in the future', self::TUE);
        $bad([], 'at least one item');
        $this->refused(fn () => $this->stock->addIssues(self::MON, [[$red, 100], [$white, 3001]]), 'only 30 of White can be given on 07-Dec-2026');
        $this->refused(fn () => $this->stock->addIssues(self::MON, [[$red, 3500], [$red, 3500]]), 'only 25 of Red');       // the same item twice
        $this->refused(fn () => $this->stock->addIssues('2026-12-04', [[$red, 100]]), 'only 0 of Red');                     // before it was added
        $this->refused(fn () => $this->stock->addIssues(self::TUE, [[$red, 100]]), 'cannot be in the future');
        $this->refused(fn () => $this->stock->saveItem(null, 'RED', true), "Item 'RED' already exists");
        $this->refused(fn () => $this->stock->saveItem(null, '  ', true), 'Enter the item name');
        $this->assertSame([3, 0], [DB::table('stock_purchases')->count(), DB::table('stock_issues')->count()]);
    }

    public function test_corrections_keep_the_stock_right_and_are_audited(): void
    {
        $red = $this->item('Red');
        $this->stock->addPurchases('2026-12-05', [[$red, 1000, 500]]);
        $added = (int) DB::table('stock_purchases')->value('id');
        $this->stock->addIssues('2026-12-06', [[$red, 800]]);
        $given = (int) DB::table('stock_issues')->value('id');

        $this->stock->updateIssue($given, 1000, '2026-12-06');       // its own old quantity does not count against it
        $this->assertSame(0, $this->left($red));
        $this->refused(fn () => $this->stock->updateIssue($given, 1001, '2026-12-06'), 'only 10 of Red');
        $this->refused(fn () => $this->stock->updatePurchase($added, 999, 500, '2026-12-05'), 'Correct the stock given first');
        $this->refused(fn () => $this->stock->updatePurchase($added, 1000, 500, self::MON), 'by 06-Dec-2026');   // added after it was given
        $this->refused(fn () => $this->stock->deletePurchase($added), 'Correct the stock given first');
        $this->stock->updatePurchase($added, 1500, 700, '2026-12-04');
        $this->assertSame([[1000, 700]], $this->stock->issues('2026-12-05', '2026-12-11')[0]->parts);            // a corrected price is used at once
        $this->stock->deleteIssue($given);
        $this->assertSame(1500, $this->left($red));
        $this->stock->deletePurchase($added);
        $this->assertSame(0, $this->left($red));
        $this->refused(fn () => $this->stock->deletePurchase($added), 'no longer exists');
        $this->refused(fn () => $this->stock->updateIssue($given, 1, self::MON), 'no longer exists');
        $this->assertStringContainsString('(before: 10 at Rs. 5.00 on 2026-12-05)', DB::table('audit_log')->where(['entity_type' => 'StockAdded', 'action' => 'Update'])->value('details'));
        $this->assertSame(1, DB::table('audit_log')->where(['entity_type' => 'StockGiven', 'action' => 'Delete'])->count());
    }

    public function test_weekly_report_runs_sunday_to_saturday(): void
    {
        Carbon::setTestNow('2026-12-20 18:00:00');
        [$red, $blue, $unused] = [$this->item('Red'), $this->item('Blue'), $this->item('Unused', false)];
        $this->stock->addPurchases('2026-11-20', [[$red, 2000, 1000]]);
        $this->stock->addPurchases('2026-12-05', [[$blue, 1050, 300], [$red, 5000, 1500]]);
        $this->stock->addIssues('2026-12-05', [[$red, 1500]]);                          // Saturday before: not in this week, but it used up the cheap stock
        $this->stock->addIssues('2026-12-06', [[$red, 200], [$blue, 50], [$red, 500]]); // Sunday; Red twice = one row
        $this->stock->addIssues('2026-12-12', [[$red, 300]]);                           // Saturday: last day of the week
        $this->stock->addIssues('2026-12-13', [[$red, 700]]);                           // next Sunday: next week

        $r = $this->reports->make('stock', self::MON, self::MON);
        $this->assertSame('06-Dec-2026 (Sun) to 12-Dec-2026 (Sat)', $r->period);
        $this->assertSame([
            ['06-Dec-2026', 'Red', '7', '5 × 10.00 + 2 × 15.00', '80.00'],
            ['06-Dec-2026', 'Blue', '0.50', '3.00', '1.50'],
            ['12-Dec-2026', 'Red', '3', '15.00', '45.00'],
            ['TOTAL', '', '', '', '126.50'],
        ], $r->rows);
        $this->assertSame([['Blue', '10'], ['Red', '45']], $r->sections[0]->rows);     // at the end of that week, not today
        $this->assertSame([['Blue', '10'], ['Red', '38']], $this->reports->make('stock', '2026-12-13', '2026-12-13')->sections[0]->rows);

        // The weekly bonus report keeps its own week (Saturday–Friday) and shows and exports the same stock tables.
        $weekly = $this->reports->make('weekly', self::MON, self::MON);
        $this->assertStringStartsWith('05-Dec-2026 (Sat) to 11-Dec-2026 (Fri)', $weekly->period);
        foreach (['2026-12-05', '2026-12-06', self::MON, '2026-12-11'] as $day) {       // every day of one bonus week shows the same stock week
            $this->assertSame([$weekly->period, $r->period], [($w = $this->reports->make('weekly', $day, $day))->period, $w->sections[0]->period]);
        }
        $this->assertSame(['Weekly Embroidery Stock Report', 'Pending Stock'], array_column($weekly->sections, 'title'));
        $this->assertSame($r->rows, $weekly->sections[0]->rows);
        $csv = CsvExporter::toCsv($weekly);
        $this->assertSame(1, substr_count($csv, "\xEF\xBB\xBF"));
        $this->assertStringContainsString("\r\n06-Dec-2026,Red,7,5 × 10.00 + 2 × 15.00,80.00\r\n", $csv);
        $this->assertStringContainsString("\r\nItem,Pending stock\r\nBlue,10\r\nRed,45\r\n", $csv);
    }

    public function test_weekly_report_is_unchanged_without_any_items(): void
    {
        $this->employee('Ahad');
        $this->assertSame([], $this->reports->make('weekly', self::MON, self::MON)->sections);
    }

    public function test_the_stock_screens(): void
    {
        $this->actingAs($admin = $this->user());
        $this->get('/stock')->assertOk()->assertSee('No items yet')->assertSee('Search in Pending stock')->assertSee('Search in Stock given this week')->assertSee('Search in Stock added this week');
        $this->get('/stock/add')->assertOk()->assertSee('Add the items first');
        $this->get('/stock/give')->assertOk()->assertSee('no pending stock');
        foreach (['Red Thread', 'White Thread', 'Needle Box'] as $name) {
            $this->post('/stock/items', ['name' => $name, 'is_active' => 1])->assertRedirect('/stock/items')->assertSessionHasNoErrors();
        }
        [$red, $white, $needle] = DB::table('stock_items')->orderBy('id')->pluck('id')->all();

        // The example given to the owner: 6,000 + 3,315 + 850 = 10,165.
        $form = ['date' => '2026-12-06', 'item_1' => $red, 'quantity_1' => '50', 'price_1' => '120', 'item_2' => $white, 'quantity_2' => '30', 'price_2' => '110.50',
            'item_4' => $needle, 'quantity_4' => '10', 'price_4' => '85', 'item_5' => '', 'quantity_5' => '', 'price_5' => ''];
        $this->from('/stock/add')->post('/stock/add', ['price_2' => '2,5', 'item_4' => ''] + $form)->assertRedirect('/stock/add')->assertSessionHasErrors();
        $this->get('/stock/add')->assertSee('Line 2, price')->assertSee('Line 4: choose the item')->assertSee('value="2,5"', false);
        $this->assertSame(0, DB::table('stock_purchases')->count());
        $this->post('/stock/add', $form + ['_once' => 'one'])->assertRedirect('/stock/add?date=2026-12-06')->assertSessionHas('success', '3 item(s) added to the stock. Total Rs. 10,165.00.');
        $this->post('/stock/add', $form + ['_once' => 'one'])->assertSessionHas('warning');                                           // double click
        $this->post('/stock/add', ['date' => self::MON, 'item_1' => ''])->assertSessionHasErrors();
        $this->get('/stock/add?date=2026-12-06')->assertSee('data-saved="1016500"', false)->assertSeeInOrder(['Red Thread', '6,000.00', 'White Thread', '3,315.00', '850.00', 'GRAND TOTAL 06-Dec-2026', '10,165.00']);
        // Changing the date keeps what was typed, on as many lines as were used.
        $this->get("/stock/add?date=2026-12-05&item_7=$red&quantity_7=4")->assertSee('name="quantity_7" value="4"', false)->assertSee('data-saved="0"', false);

        $this->get('/stock/give')->assertOk()->assertSee('Red Thread — 50 pending')->assertDontSee('name="price_1"', false);
        $this->post('/stock/give', ['date' => self::MON, 'item_1' => $red, 'quantity_1' => '20', 'item_2' => $needle, 'quantity_2' => '4'])->assertRedirect('/stock?date='.self::MON)->assertSessionHasNoErrors();
        $this->from('/stock/give')->post('/stock/give', ['date' => self::MON, 'item_1' => $red, 'quantity_1' => '31'])->assertRedirect('/stock/give')->assertSessionHasErrors();
        $this->get('/stock/give')->assertSee('only 30 of Red Thread can be given')->assertSee('value="31"', false);
        $this->get('/stock')->assertOk()->assertSeeInOrder(['Pending stock', 'Needle Box', '<b>6</b>', 'Red Thread', '<b>30</b>', 'Stock given this week', '120.00', '2,400.00', '340.00', '2,740.00', 'Stock added this week', '10,165.00'], false);

        $page = $this->get('/stock')->getContent();
        $this->assertSame(3, substr_count($page, 'data-search '));                          // one search box per list
        $this->assertStringContainsString('data-find="Red Thread 07-Dec-2026" data-paisa="240000"', $page);
        $given = (int) DB::table('stock_issues')->value('id');
        $added = (int) DB::table('stock_purchases')->value('id');
        $this->get("/stock/issues/$given/edit")->assertOk()->assertSee('value="20"', false)->assertDontSee('Price of one');
        $this->put("/stock/issues/$given", ['quantity' => '25', 'date' => '2026-12-06'])->assertSessionHasNoErrors();
        $this->get("/stock/purchases/$added/edit")->assertOk()->assertSee('value="120.00"', false);
        $this->put("/stock/purchases/$added", ['quantity' => '50', 'price' => '100', 'date' => '2026-12-06'])->assertSessionHasNoErrors();
        $this->delete("/stock/purchases/$added")->assertSessionHasErrors();
        $this->get('/reports?report=weekly&to=2026-12-07')->assertOk()->assertSeeInOrder(['Weekly Bonus &amp; Payment Report', 'Weekly Embroidery Stock Report', '06-Dec-2026', 'Red Thread', '2,500.00', 'Pending Stock', 'Red Thread', '25'], false);
        $this->get('/reports?report=stock&to=2026-12-07')->assertOk()->assertSee('Pending stock');
        $this->delete("/stock/issues/$given")->assertSessionHasNoErrors();
        $this->delete("/stock/purchases/$added")->assertSessionHasNoErrors();
        $this->put("/stock/items/$red", ['name' => 'Red'])->assertRedirect('/stock/items');                                            // unticked = inactive
        $this->get('/stock/items')->assertDontSee("/stock/items/$red/edit");
        $this->get('/stock/items?inactive=1&q=red')->assertSee("/stock/items/$red/edit")->assertSee('Inactive');
        $this->get('/stock/items/999/edit')->assertNotFound();
        $this->get('/stock/issues/999/edit')->assertNotFound();
        $this->assertSame([$admin->name], DB::table('audit_log')->whereIn('entity_type', ['StockItem', 'StockAdded', 'StockGiven'])->distinct()->pluck('user_name')->all());
    }

    public function test_staff_enter_stock_but_do_not_correct_it(): void
    {
        $this->actingAs($this->user(User::STAFF));
        $this->post('/stock/items', ['name' => 'Red', 'is_active' => 1])->assertSessionHasNoErrors();
        $line = ['date' => self::MON, 'item_1' => DB::table('stock_items')->value('id'), 'quantity_1' => '2'];
        $this->post('/stock/add', $line + ['price_1' => '10'])->assertSessionHasNoErrors();
        $this->post('/stock/give', $line)->assertSessionHasNoErrors();
        $id = (int) DB::table('stock_issues')->value('id');
        $this->get('/stock')->assertOk()->assertDontSee("/stock/issues/$id/edit")->assertSee('Only an administrator can correct');
        $this->delete("/stock/issues/$id")->assertForbidden();
        $this->assertSame(1, DB::table('stock_issues')->count());
    }
}
