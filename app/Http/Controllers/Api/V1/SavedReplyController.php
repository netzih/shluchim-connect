<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\SavedReply;
use Illuminate\Http\JsonResponse;

class SavedReplyController extends Controller
{
    /**
     * The organization's saved replies, for the picker next to the reply box.
     */
    public function index(Organization $organization): JsonResponse
    {
        return response()->json([
            'data' => $organization->savedReplies()->get()->map(fn (SavedReply $reply): array => [
                'id' => $reply->id,
                'title' => $reply->title,
                'body' => $reply->body,
            ]),
        ]);
    }
}
