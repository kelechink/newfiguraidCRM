<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->string('source', 120)->nullable()->change());
        // Tags typed as plain text before the tags field existed: turn "a, b" into ["a","b"].
        foreach (['deals', 'contacts'] as $table) {
            foreach (DB::table($table)->whereNotNull('tags')->get(['id', 'tags']) as $r) {
                $v = json_decode($r->tags, true);
                if (is_string($v)) {
                    DB::table($table)->where('id', $r->id)->update(['tags' => json_encode(array_values(array_filter(array_map('trim', explode(',', $v)))))]);
                }
            }
        }
    }

    public function down(): void {}
};
