<?php

namespace App\Domain\Crm;

/** Canonical required lead fields for API + schema (FE asterisks). */
final class LeadFormRequirements
{
    /** POST /leads */
    public const CREATE = [
        'name',
        'lead_source',
        'current_stage',
        'organization_type',
        'product_interest',
    ];

    /** PUT capture block on lead detail */
    public const CAPTURE = [
        'lead_source',
        'organization_type',
        'product_interest',
    ];

    public const CAPTURE_FIELDS = [
        'lead_source',
        'organization_type',
        'customer_segment',
        'industry',
        'geo_location',
        'product_interest',
    ];

    public static function schemaPayload(): array
    {
        return [
            'create' => self::CREATE,
            'capture' => self::CAPTURE,
        ];
    }
}