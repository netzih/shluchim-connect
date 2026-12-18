<?php

namespace App\Crm;

/**
 * The donor's receipt page for a gift. $needsName: the donor has no name in the CRM yet, so the page asks
 * for one (and the thank-you text says so).
 */
final readonly class CrmReceiptLink
{
    public function __construct(public string $url, public bool $needsName = false) {}
}
