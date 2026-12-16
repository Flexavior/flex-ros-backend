<?php

namespace Tests\Feature\Api;

use App\Domain\Crm\CustomerStatus;
use App\Domain\Crm\LeadConversionService;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadReopenApiTest extends TestCase
{
    use RefreshDatabase;

    protected function seedRoles(): void
    {
        $this->seed(\Database\Seeders\RoleAndUserSeeder::class);
    }

    public function test_senior_staff_can_reopen_converted_lead_to_contacted(): void
    {
        $this->seedRoles();
        $ss = User::where('email', 'senior.staff@mss.test')->first();

        $lead = Lead::factory()->create([
            'owner_id' => $ss->id,
            'created_by' => $ss->id,
            'current_stage' => 'Qualified',
            'status' => Lead::STATUS_QUALIFIED,
        ]);

        $this->actingAs($ss);
        $customer = app(LeadConversionService::class)->convert($lead, [], $ss->id);

        $this->assertSame(Lead::STATUS_CONVERTED, $lead->fresh()->status);

        $res = $this->postJson("/api/v1/leads/{$lead->id}/reopen", [
            'reason' => 'Import correction — resume lead pipeline',
            'current_stage' => 'Contacted',
        ])->assertOk();

        $lead->refresh();
        $this->assertSame(Lead::STATUS_CONTACTED, $lead->status);
        $this->assertSame('Contacted', $lead->current_stage);
        $this->assertNull($lead->customer_id);

        $customer->refresh();
        $this->assertNull($customer->lead_id);
        $this->assertSame($customer->client_id, $res->json('customer.client_id'));

        $this->assertDatabaseHas('lead_reopen_audits', [
            'lead_id' => $lead->id,
            'user_id' => $ss->id,
            'new_lead_status' => Lead::STATUS_CONTACTED,
        ]);
    }

    public function test_reopen_to_lost_for_dead_opportunity(): void
    {
        $this->seedRoles();
        $ss = User::where('email', 'senior.staff@mss.test')->first();
        $lead = Lead::factory()->create([
            'owner_id' => $ss->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Qualified',
        ]);
        app(LeadConversionService::class)->convert($lead, [], $ss->id);

        $this->actingAs($ss)->postJson("/api/v1/leads/{$lead->id}/reopen", [
            'reason' => 'No deal after import review',
            'current_stage' => 'Lost',
        ])->assertOk();

        $this->assertSame(Lead::STATUS_LOST, $lead->fresh()->status);
    }

    public function test_sales_cannot_reopen(): void
    {
        $this->seedRoles();
        $sales = User::where('email', 'sales@mss.test')->first();
        $lead = Lead::factory()->create([
            'owner_id' => $sales->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Qualified',
        ]);
        app(LeadConversionService::class)->convert($lead, [], $sales->id);

        $this->actingAs($sales)->postJson("/api/v1/leads/{$lead->id}/reopen", [
            'reason' => 'Should fail',
            'current_stage' => 'Contacted',
        ])->assertStatus(403);
    }

    public function test_staff_cannot_reopen(): void
    {
        $this->seedRoles();
        $staff = User::where('email', 'staff@mss.test')->first();
        $lead = Lead::factory()->create([
            'owner_id' => $staff->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Qualified',
        ]);
        app(LeadConversionService::class)->convert($lead, [], $staff->id);

        $this->actingAs($staff)->postJson("/api/v1/leads/{$lead->id}/reopen", [
            'reason' => 'Nope',
            'current_stage' => 'Contacted',
        ])->assertStatus(403);
    }

    public function test_churned_customer_unlinked_on_reopen(): void
    {
        $this->seedRoles();
        $supervisor = User::where('email', 'supervisor@mss.test')->first();
        $lead = Lead::factory()->create([
            'owner_id' => $supervisor->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Qualified',
        ]);
        $customer = app(LeadConversionService::class)->convert($lead, [], $supervisor->id);
        $customer->update(['status' => CustomerStatus::CHURNED]);

        $this->actingAs($supervisor)->postJson("/api/v1/leads/{$lead->id}/reopen", [
            'reason' => 'Inactive customer — new sales cycle on lead',
            'current_stage' => 'New',
        ])->assertOk();

        $this->assertSame(CustomerStatus::CHURNED, $customer->fresh()->status);
        $this->assertNull($customer->fresh()->lead_id);
    }
}