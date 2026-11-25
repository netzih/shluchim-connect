<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Organizations bind by slug in URLs; the channel uses the plain id the inbox gets from /api/v1/me.
Broadcast::channel('organizations.{organizationId}', function (User $user, int $organizationId): bool {
    return $user->organizations()->whereKey($organizationId)->exists();
});
