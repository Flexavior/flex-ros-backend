<?php

namespace Tests\Unit\Domain\Crm;

use App\Domain\Crm\LeadConversionService;
use App\Models\Lead;
use App\Models\ProductService;
use App\Models\PipelineStage;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadConversionServiceTest extends TestCase
{
    use RefreshDatabase;

    // UT-05: conversion closes the lead
    public function test_conversion_marks_lead_converted(): void
    {
        $user = User::factory()->create();
        PipelineStage::create(['code' => 'onboarding', 'name' => 'Onboarding']);
        PipelineStage::create(['code' => 'contract_sign_off', 'name' => 'Contract Sign-off']);
        Setting::put('crm.checklists.onboarding', [['title' => 'Docs collected']]);
        Setting::put('crm.checklists.contract_sign_off', [['title' => 'Contract signed']]);

        $lead = Lead::factory()->create([
            'name' => 'Acme Corp',
            'status' => 'qualified',
            'owner_id' => $user->id,
        ]);

        $service = app(LeadConversionService::class);
        $customer = $service->convert($lead, [], $user->id);

        $this->assertSame(Lead::STATUS_CONVERTED, $lead->fresh()->status);
        $this->assertSame($customer->id, $lead->fresh()->customer_id);
    }

    // UT-04 (integration): checklists instantiated on conversion
    public function test_conversion_instantiates_dynamic_checklists(): void
    {
        $user = User::factory()->create();
        PipelineStage::create(['code' => 'onboarding', 'name' => 'Onboarding']);
        PipelineStage::create(['code' => 'contract_sign_off', 'name' => 'Contract Sign-off']);
        Setting::put('crm.checklists.onboarding', [
            ['title' => 'Client documents collected'],
            ['title' => 'Bank account'],
        ]);
        Setting::put('crm.checklists.contract_sign_off', [
            ['title' => 'NDA signed'],
            ['title' => 'Contract signed'],
        ]);

        $lead = Lead::factory()->create(['owner_id' => $user->id]);
        $customer = app(LeadConversionService::class)->convert($lead, [], $user->id);

        $this->assertSame(4, $customer->checklistCompletions()->count());
    }

    // Products/services are mapped to the new customer
    public function test_conversion_maps_products(): void
    {
        $user = User::factory()->create();
        $svcA = ProductService::create(['code' => 'APP', 'name' => 'Mobile App Dev', 'type' => 'service']);
        $svcB = ProductService::create(['code' => 'WEB', 'name' => 'Website', 'type' => 'service']);

        $lead = Lead::factory()->create(['owner_id' => $user->id]);
        $customer = app(LeadConversionService::class)->convert($lead, [$svcA->id, $svcB->id], $user->id);

        $this->assertSame(2, $customer->products()->count());
        $this->assertTrue($customer->products->contains('id', $svcA->id));
    }

    public function test_conversion_persists_agreed_prices(): void
    {
        $user = User::factory()->create();
        $svc = ProductService::create(['code' => 'APP', 'name' => 'Mobile App Dev', 'type' => 'service', 'price' => 1000]);
        $lead = Lead::factory()->create(['owner_id' => $user->id]);

        $customer = app(LeadConversionService::class)->convert(
            $lead,
            [$svc->id],
            $user->id,
            null,
            [$svc->id => 8500.50],
        );

        $this->assertDatabaseHas('customer_products', [
            'customer_id' => $customer->id,
            'product_service_id' => $svc->id,
            'agreed_price' => 8500.50,
        ]);
    }

    public function test_conversion_computes_unit_price_from_agreed_and_units(): void
    {
        $user = User::factory()->create();
        $svc = ProductService::create(['code' => 'LIC', 'name' => 'License', 'type' => 'service']);
        $lead = Lead::factory()->create(['owner_id' => $user->id]);

        app(LeadConversionService::class)->convert(
            $lead,
            [$svc->id],
            $user->id,
            null,
            [$svc->id => 1000],
            [$svc->id => 4],
        );

        $this->assertDatabaseHas('customer_products', [
            'product_service_id' => $svc->id,
            'agreed_price' => 1000,
            'unit' => 4,
            'unit_price' => 250,
        ]);
    }

    // Client ID format + uniqueness on conversion
    public function test_conversion_generates_client_id(): void
    {
        $user = User::factory()->create();
        $lead = Lead::factory()->create(['owner_id' => $user->id]);

        $customer = app(LeadConversionService::class)->convert($lead, [], $user->id);

        $this->assertMatchesRegularExpression('/^\d{6}_C\d+$/', $customer->client_id);
    }

    // Double conversion is rejected
    public function test_double_conversion_throws(): void
    {
        $user = User::factory()->create();
        $lead = Lead::factory()->create(['owner_id' => $user->id]);
        $service = app(LeadConversionService::class);

        $service->convert($lead, [], $user->id);

        $this->expectException(\InvalidArgumentException::class);
        $service->convert($lead->fresh(), [], $user->id);
    }

    public function test_conversion_reuses_linked_customer(): void
    {
        $user = User::factory()->create();
        $customer = \App\Models\Customer::create([
            'client_id' => '251201_C20',
            'name' => 'Linked Co',
            'status' => 'active',
            'owner_id' => $user->id,
            'created_by' => $user->id,
        ]);
        $lead = Lead::factory()->create([
            'owner_id' => $user->id,
            'status' => 'qualified',
            'current_stage' => 'Won',
            'customer_id' => $customer->id,
        ]);
        $customer->update(['lead_id' => $lead->id]);

        $converted = app(LeadConversionService::class)->convert($lead, [], $user->id);

        $this->assertSame($customer->id, $converted->id);
        $this->assertSame('251201_C20', $converted->client_id);
        $this->assertSame(Lead::STATUS_CONVERTED, $lead->fresh()->status);
        $this->assertSame(1, \App\Models\Customer::query()->count());
    }
}
