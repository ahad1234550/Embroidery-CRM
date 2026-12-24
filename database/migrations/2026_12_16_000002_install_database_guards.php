<?php

use App\Support\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        DatabaseGuards::installIfAllowed();
    }

    public function down(): void
    {
        DatabaseGuards::remove();
    }
};
