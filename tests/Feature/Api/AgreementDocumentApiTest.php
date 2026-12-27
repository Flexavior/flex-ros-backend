<?php

namespace Tests\Feature\Api;

use App\Models\Agreement;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AgreementDocumentApiTest extends TestCase
{
    use RefreshDatabase;

    protected function seedRoles(): void
    {
        $this->seed(\Database\Seeders\RoleAndUserSeeder::class);
    }

    public function test_sales_can_upload_executed_contract_and_download(): void
    {
        Storage::fake('local');
        $this->seedRoles();

        $sales = User::where('email', 'sales@mss.test')->first();
        $customer = Customer::create([
            'client_id' => '251215_C99',
            'name' => 'Upload Test Co',
            'status' => 'onboarding',
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
        ]);

        $file = UploadedFile::fake()->create('signed-contract.pdf', 120, 'application/pdf');

        $res = $this->actingAs($sales)->postJson('/api/v1/agreements', [
            'customer_id' => $customer->id,
            'type' => 'contract',
            'title' => 'IT Managed Service FY26',
            'file' => $file,
            'mark_executed' => true,
        ]);

        $res->assertCreated();
        $id = $res->json('id');
        $this->assertSame('signed', $res->json('status'));
        $this->assertNotNull($res->json('storage_path'));

        $agreement = Agreement::findOrFail($id);
        $this->assertTrue(Storage::disk('local')->exists($agreement->storage_path));

        $this->actingAs($sales)
            ->get("/api/v1/agreements/{$id}/document")
            ->assertOk();
    }

    public function test_renewal_type_upload(): void
    {
        Storage::fake('local');
        $this->seedRoles();
        $sales = User::where('email', 'sales@mss.test')->first();
        $customer = Customer::create([
            'client_id' => '251215_C98',
            'name' => 'Renewal Test Co',
            'status' => 'active',
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
        ]);

        $this->actingAs($sales)->postJson('/api/v1/agreements', [
            'customer_id' => $customer->id,
            'type' => 'renewal',
            'title' => 'Renewal 2027',
            'file' => UploadedFile::fake()->create('renewal.pdf', 50, 'application/pdf'),
            'mark_executed' => true,
        ])->assertCreated()->assertJsonPath('type', 'renewal');
    }

    public function test_lead_won_without_convert_stays_open(): void
    {
        $this->seedRoles();
        $sales = User::where('email', 'sales@mss.test')->first();
        $lead = Lead::factory()->create([
            'owner_id' => $sales->id,
            'created_by' => $sales->id,
            'status' => 'qualified',
            'current_stage' => 'Qualified',
        ]);

        $this->actingAs($sales)
            ->putJson("/api/v1/leads/{$lead->id}", ['current_stage' => 'Won'])
            ->assertOk()
            ->assertJsonPath('current_stage', 'Won');

        $this->assertNotSame('converted', $lead->fresh()->status);
    }
}