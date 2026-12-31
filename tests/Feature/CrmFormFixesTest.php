<?php

namespace Tests\Feature;

use App\Filament\Resources\Deals\Pages\CreateDeal;
use App\Models\BusinessUnit;
use App\Models\Company;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\User;
use Database\Seeders\CoreSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Deal and contact forms: named contacts, pipeline stages, inline new company, long sources, tags; no 404 on /create. */
class CrmFormFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CoreSeeder::class, DemoSeeder::class]);
        $this->actingAs(User::where('email', 'admin@figuraid.test')->firstOrFail());
    }

    public function test_create_url_of_a_popup_page_opens_the_popup_instead_of_404(): void
    {
        $this->get('/app/companies/create')->assertRedirect('/app/companies?action=create');
    }

    public function test_deal_saves_with_long_source_tags_and_a_company_added_from_the_form(): void
    {
        $unit = BusinessUnit::where('code', 'FIGUREWEB')->firstOrFail();
        $pipe = Pipeline::where('unit_id', $unit->id)->firstOrFail();
        $stage = $pipe->stages()->orderBy('position')->firstOrFail();

        $lw = Livewire::test(CreateDeal::class)
            ->set('data.unit_id', $unit->id)
            ->set('data.pipeline_id', $pipe->id)
            ->set('data.stage_id', $stage->id);

        $lw->callFormComponentAction('company_id', 'createOption', ['name' => 'Skin Allure Test'])
            ->set('data.title', 'Custom system')
            ->set('data.value', 250000)
            ->set('data.tags', ['promo', 'meta-ads'])
            ->set('data.source', 'Direct discussion with Kelechi on 29 December 2026 at the office')
            ->call('create')
            ->assertHasNoFormErrors();

        $deal = Deal::where('title', 'Custom system')->firstOrFail();
        $this->assertSame(Company::where('name', 'Skin Allure Test')->value('id'), $deal->company_id);
        $this->assertSame(['promo', 'meta-ads'], $deal->tags);
    }

    public function test_stage_choices_follow_the_pipeline(): void
    {
        $tel = Pipeline::where('name', 'Telecom sales')->firstOrFail();
        $lw = Livewire::test(CreateDeal::class)->set('data.pipeline_id', $tel->id);
        $options = $lw->instance()->form->getComponent('stage_id')->getOptions();
        $this->assertContains('Test traffic', $options);
        $this->assertNotContains('Enrolled', $options);
    }
}
