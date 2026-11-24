<?php

namespace App\Crm;

final readonly class CrmContact
{
    public function __construct(public string $id, public string $name) {}
}
