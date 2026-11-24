<?php

namespace App\Payments;

use App\Models\Organization;

class PaymentManager
{
    public const PROCESSORS = ['payarc' => 'PayArc', 'stripe' => 'Stripe'];

    public static function for(Organization $organization): ?PaymentGateway
    {
        return match ($organization->payment_processor) {
            'payarc' => filled($organization->payarc_bearer_token) && filled($organization->payarc_client_id) ? new PayarcGateway($organization) : null,
            'stripe' => filled($organization->stripe_secret_key) && filled($organization->stripe_publishable_key) ? new StripeGateway($organization) : null,
            default => null,
        };
    }
}
