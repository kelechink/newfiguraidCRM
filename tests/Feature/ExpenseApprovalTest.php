<?php

namespace Tests\Feature;

use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Resources\Expenses\Tables\ExpensesTable;
use App\Models\BusinessUnit;
use App\Models\Expense;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Only the Super Admin may approve their own expense entries; everyone else needs a second approver. */
class ExpenseApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function expense(string $by, float $ngn = 20000): Expense
    {
        return Expense::forceCreate(['unit_id' => BusinessUnit::where('code', 'HQ')->value('id') ?? BusinessUnit::value('id'), 'description' => 'Electricity', 'amount' => $ngn, 'currency' => 'NGN', 'fx_rate' => 1, 'amount_ngn' => $ngn, 'date' => today(), 'status' => 'requested', 'requested_by_id' => $by]);
    }

    public function test_super_admin_can_approve_own_entries_in_bulk_but_finance_cannot(): void
    {
        $this->seed(CoreSeeder::class);
        $boss = $this->makeUser('super_admin');
        $finance = $this->makeUser('finance');

        $this->actingAs($finance);
        $own = $this->expense($finance->id);
        $this->assertSame('your own request (another approver needed)', ExpensesTable::approve($own));
        $this->assertSame('requested', $own->fresh()->status);

        $this->actingAs($boss);
        $mine = collect([$this->expense($boss->id, 7965750), $this->expense($boss->id), $this->expense($boss->id)]);
        Livewire::test(ListExpenses::class)->callTableBulkAction('approveSelected', $mine->pluck('id')->all())->assertHasNoTableBulkActionErrors();
        foreach ($mine as $e) {
            $this->assertSame('approved', $e->fresh()->status);
            $this->assertSame($boss->id, $e->fresh()->approved_by_id);
        }
    }
}
