<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Daily usage per customer by route type (TDM / CLI / CC / SMS), checked against the going (active sell deck) rate,
// and linked to the invoice that billed it so the same minutes are never invoiced twice.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('traffic_entries', function (Blueprint $t) {
            $t->string('route_type', 6)->default('cli')->after('vendor_carrier_id'); // tdm cli cc sms
            $t->decimal('deck_rate', 12, 6)->nullable()->after('sell_rate'); // going rate on that date (active sell deck)
            $t->string('rate_note')->nullable()->after('deck_rate'); // why the charged rate differs from the going rate
            $t->foreignUlid('invoice_id')->nullable()->after('cost')->constrained()->nullOnDelete();
            $t->index(['date', 'route_type']);
            $t->index(['customer_carrier_id', 'invoice_id']);
        });
        // Playbooks can follow a role: everyone holding it gets the tasks (e.g. the Head of Telecom's daily desk).
        Schema::table('playbooks', fn (Blueprint $t) => $t->string('assign_role', 40)->nullable()->after('owner_id'));
    }

    public function down(): void
    {
        Schema::table('playbooks', fn (Blueprint $t) => $t->dropColumn('assign_role'));
        Schema::table('traffic_entries', function (Blueprint $t) {
            $t->dropIndex(['date', 'route_type']);
            $t->dropIndex(['customer_carrier_id', 'invoice_id']);
            $t->dropConstrainedForeignId('invoice_id');
            $t->dropColumn(['route_type', 'deck_rate', 'rate_note']);
        });
    }
};
