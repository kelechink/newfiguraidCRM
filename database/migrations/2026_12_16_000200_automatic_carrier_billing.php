<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic carrier billing: where each customer's invoices go, whether they are settled in naira,
 * and the switch check + approval that releases each cycle invoice by email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carriers', function (Blueprint $t) {
            $t->string('billing_email')->nullable()->after('rate_email');
            $t->text('billing_cc')->nullable()->after('billing_email');
            $t->boolean('auto_invoice')->default(false)->after('billing_cc');
            $t->string('settle_currency', 3)->nullable()->after('currency'); // null = invoice in the deck currency; NGN = convert at the day's rate
        });
        Schema::table('invoices', function (Blueprint $t) {
            $t->string('source_currency', 3)->nullable(); // deck currency when the invoice was converted (e.g. USD → NGN)
            $t->decimal('source_rate', 14, 4)->nullable(); // ₦ per unit of source_currency used for the conversion
            $t->string('review_status', 10)->nullable(); // pending approved
            $t->dateTime('review_due_at')->nullable();
            $t->foreignUlid('verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('verified_at')->nullable();
            $t->string('switch_duration', 20)->nullable();
            $t->decimal('switch_amount', 18, 4)->nullable();
            $t->dateTime('emailed_at')->nullable();
            $t->text('emailed_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('verified_by_id');
            $t->dropColumn(['source_currency', 'source_rate', 'review_status', 'review_due_at', 'verified_at', 'switch_duration', 'switch_amount', 'emailed_at', 'emailed_to']);
        });
        Schema::table('carriers', fn (Blueprint $t) => $t->dropColumn(['billing_email', 'billing_cc', 'auto_invoice', 'settle_currency']));
    }
};
