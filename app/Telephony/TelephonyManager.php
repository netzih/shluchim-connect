<?php

namespace App\Telephony;

use App\Models\Organization;

class TelephonyManager
{
    /**
     * @var array<string, string> provider key => name, for settings
     */
    public const PROVIDERS = [
        TwilioProvider::KEY => 'Twilio',
        TelnyxProvider::KEY => 'Telnyx',
    ];

    public static function for(Organization $organization): TelephonyProvider
    {
        return match ($organization->telephony_provider) {
            TelnyxProvider::KEY => new TelnyxProvider($organization),
            default => new TwilioProvider($organization),
        };
    }
}
