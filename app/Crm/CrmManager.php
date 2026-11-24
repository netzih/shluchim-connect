<?php

namespace App\Crm;

use App\Models\Organization;

class CrmManager
{
    public static function for(Organization $organization): ?CrmConnector
    {
        if (blank($organization->crm_url) || blank($organization->crm_api_key)) {
            return null;
        }

        return match ($organization->crm_driver) {
            'civicrm' => new CiviCrmConnector($organization),
            'salesforce' => filled($organization->crm_client_id) ? new SalesforceConnector($organization) : null,
            default => null,
        };
    }
}
