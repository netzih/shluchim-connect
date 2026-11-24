<?php

namespace App\Http\Controllers\Twilio;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\InboundMessages;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Twilio\TwiML\MessagingResponse;

/**
 * Receives texts sent to a Twilio organization's number, and delivery updates for texts it sent.
 */
class SmsController extends Controller
{
    public function __construct(private InboundMessages $inbound) {}

    public function incoming(Request $request, Organization $organization): Response
    {
        $this->inbound->receive(
            $organization,
            (string) $request->input('From'),
            (string) $request->input('Body', ''),
            $this->media($request),
            (string) $request->input('MessageSid'),
        );

        // An empty response: no auto-reply.
        return response((string) new MessagingResponse, 200, ['Content-Type' => 'text/xml']);
    }

    public function status(Request $request, Organization $organization): Response
    {
        $this->inbound->updateStatus(
            $organization,
            (string) $request->input('MessageSid'),
            $request->input('MessageStatus'),
            $request->input('ErrorCode'),
        );

        return response('', 204);
    }

    /**
     * @return list<array{url: string, content_type: string}>|null
     */
    private function media(Request $request): ?array
    {
        $count = (int) $request->input('NumMedia', 0);
        $media = [];

        for ($i = 0; $i < min($count, 10); $i++) {
            if ($url = $request->input("MediaUrl{$i}")) {
                $media[] = ['url' => $url, 'content_type' => (string) $request->input("MediaContentType{$i}")];
            }
        }

        return $media ?: null;
    }
}
