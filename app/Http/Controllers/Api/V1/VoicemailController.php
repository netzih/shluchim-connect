<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\VoicemailResource;
use App\Models\Organization;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class VoicemailController extends Controller
{
    public function index(Organization $organization): AnonymousResourceCollection
    {
        return VoicemailResource::collection(
            $organization->voicemails()->with(['extension', 'conversation'])->latest()->paginate(30)
        );
    }
}
