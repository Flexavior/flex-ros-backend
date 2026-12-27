<?php

namespace Tests\Feature\Api;

use App\Domain\Crm\LeadConversionService;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadLinkCustomerApiTest extends TestCase
{
    use RefreshDatabase;

    protected function seedRoles(): void
    {
        $this->seed(\Database\Seeders\RoleAndUserSeeder::class);
    }

    public function test_won_before_convert_keeps_lead_open(): void
    {
        $this->seedRoles();
        $sales = User::where('email', 'sales@mss.test')->first();
        $lead = Lead::factory()->create([
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Qualified',
        ]);

        $this->actingAs($sales)
            ->putJson("/api/v1/leads/{$lead->id}", ['current_stage' => 'Won'])
            ->assertOk()
            ->assertJsonPath('current_stage', 'Won');

        $lead->refresh();
        $this->assertSame('Won', $lead->current_stage);
        $this->assertNotSame(Lead::STATUS_CONVERTED, $lead->status);
        $this->assertNull($lead->customer_id);
    }

    public function test_link_open_lead_to_existing_customer_keeps_lead_and_client_id(): void
    {
        $this->seedRoles();
        $sales = User::where('email', 'sales@mss.test')->first();
        $admin = User::where('email', 'admin@mss.test')->first();

        $customer = Customer::create([
            'client_id' => '251201_C10',
            'name' => 'Imported Co',
            'status' => 'active',
            'owner_id' => $admin->id,
            'created_by' => $admin->id,
        ]);

        $lead = Lead::factory()->create([
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Won',
            'name' => 'Imported Co cycle',
        ]);

        $this->actingAs($sales)
            ->postJson("/api/v1/leads/{$lead->id}/link-customer", [
                'client_id' => '251201_C10',
            ])
            ->assertOk()
            ->assertJsonPath('customer.client_id', '251201_C10')
            ->assertJsonPath('lead.id', $lead->id);

        $lead->refresh();
        $customer->refresh();
        $this->assertSame($customer->id, $lead->customer_id);
        $this->assertSame($lead->id, $customer->lead_id);
        $this->assertNotSame(Lead::STATUS_CONVERTED, $lead->status);
        $this->assertSame(1, Customer::query()->where('client_id', '251201_C10')->count());

        $this->actingAs($sales)
            ->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('customer.client_id', '251201_C10');
    }

    public function test_convert_reuses_linked_customer(): void
    {
        $this->seedRoles();
        $sales = User::where('email', 'sales@mss.test')->first();

        \App\Models\PipelineStage::firstOrCreate(['code' => 'onboarding'], ['name' => 'Onboarding']);
        \App\Models\PipelineStage::firstOrCreate(['code' => 'contract_sign_off'], ['name' => 'Contract Sign-off']);

        $customer = Customer::create([
            'client_id' => '251201_C11',
            'name' => 'Existing Co',
            'status' => 'active',
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
        ]);

        $lead = Lead::factory()->create([
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Won',
        ]);

        $this->actingAs($sales)
            ->postJson("/api/v1/leads/{$lead->id}/link-customer", ['customer_id' => $customer->id])
            ->assertOk();

        $res = $this->actingAs($sales)
            ->postJson("/api/v1/leads/{$lead->id}/convert", [])
            ->assertCreated();

        $this->assertSame($customer->id, $res->json('id'));
        $this->assertSame('251201_C11', $res->json('client_id'));
        $this->assertSame(Lead::STATUS_CONVERTED, $lead->fresh()->status);
        $this->assertSame('Won', $lead->fresh()->current_stage);
        $this->assertSame(1, Customer::query()->count());
    }

    public function test_convert_with_existing_client_id_does_not_duplicate(): void
    {
        $this->seedRoles();
        $sales = User::where('email', 'sales@mss.test')->first();

        $customer = Customer::create([
            'client_id' => '251201_C12',
            'name' => 'Existing Co',
            'status' => 'active',
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
        ]);

        $lead = Lead::factory()->create([
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Qualified',
        ]);

        $res = $this->actingAs($sales)
            ->postJson("/api/v1/leads/{$lead->id}/convert", ['client_id' => '251201_C12'])
            ->assertCreated();

        $this->assertSame($customer->id, $res->json('id'));
        $this->assertSame(1, Customer::query()->count());
        $this->assertSame($customer->id, $lead->fresh()->customer_id);
    }

    public function test_staff_cannot_link_customer(): void
    {
        $this->seedRoles();
        $staff = User::where('email', 'staff@mss.test')->first();
        $customer = Customer::create([
            'client_id' => '251201_C13',
            'name' => 'Existing Co',
            'status' => 'active',
            'owner_id' => $staff->id,
            'created_by' => $staff->id,
        ]);
        $lead = Lead::factory()->create([
            'owner_id' => $staff->id,
            'created_by' => $staff->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Qualified',
        ]);

        $this->actingAs($staff)
            ->postJson("/api/v1/leads/{$lead->id}/link-customer", ['client_id' => $customer->client_id])
            ->assertStatus(403);
    }

    public function test_link_unknown_client_id_is_rejected(): void
    {
        $this->seedRoles();
        $sales = User::where('email', 'sales@mss.test')->first();
        $lead = Lead::factory()->create([
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
            'status' => Lead::STATUS_QUALIFIED,
            'current_stage' => 'Qualified',
        ]);

        $this->actingAs($sales)
            ->postJson("/api/v1/leads/{$lead->id}/link-customer", ['client_id' => 'NO-SUCH-ID'])
            ->assertStatus(422);
    }
}
