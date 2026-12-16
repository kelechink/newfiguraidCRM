<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keep usage to the second (4 decimals of a minute) so totals match the switch's mm:ss exactly. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('traffic_entries', fn (Blueprint $t) => $t->decimal('minutes', 16, 4)->change());
    }

    public function down(): void
    {
        Schema::table('traffic_entries', fn (Blueprint $t) => $t->decimal('minutes', 14, 2)->change());
    }
};
