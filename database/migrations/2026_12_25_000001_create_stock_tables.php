<?php

use App\Support\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Embroidery stock (website only, rules S1–S9): items, stock added with its price, and stock given.
 * Quantities are whole-number hundredths and prices are paisa. Totals, pending stock and the price of stock given are
 * always computed, never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_items', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100)->unique();
            $t->boolean('is_active')->default(true);
            $this->stamps($t);
        });

        Schema::create('stock_purchases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('stock_items')->restrictOnDelete();
            $t->bigInteger('quantity_x100');
            $t->bigInteger('price_paisa');                              // for one unit
            $t->date('purchase_date')->index();
            $t->string('user_name')->nullable();
            $this->stamps($t);
            $t->index(['item_id', 'purchase_date', 'quantity_x100']);   // covers "added per item"
        });

        Schema::create('stock_issues', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('stock_items')->restrictOnDelete();
            $t->bigInteger('quantity_x100');
            $t->date('issue_date')->index();
            $t->string('user_name')->nullable();
            $this->stamps($t);
            $t->index(['item_id', 'issue_date', 'quantity_x100']);      // covers "given per item"
        });

        DB::statement('ALTER TABLE stock_purchases ADD CONSTRAINT chk_stock_purchases_values CHECK (quantity_x100 > 0 AND price_paisa > 0)');
        DB::statement('ALTER TABLE stock_issues ADD CONSTRAINT chk_stock_issues_quantity CHECK (quantity_x100 > 0)');
        DatabaseGuards::installIfAllowed();
    }

    public function down(): void
    {
        foreach (['stock_issues', 'stock_purchases', 'stock_items'] as $table) {
            Schema::dropIfExists($table);   // their guard triggers go with them
        }
    }

    private function stamps(Blueprint $t): void
    {
        $t->dateTime('created_at');
        $t->dateTime('updated_at');
    }
};
