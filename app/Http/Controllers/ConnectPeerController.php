<?php

namespace App\Http\Controllers;

use App\Models\ConnectPeer;
use App\Services\Connect\ConnectException;
use App\Services\Connect\ConnectManager;
use App\Services\Connect\ConnectSyncManager;
use App\Services\Connect\PeerClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConnectPeerController extends Controller
{
    public function __construct(
        private ConnectManager $connect,
        private ConnectSyncManager $sync,
    ) {}

    public function handshake(Request $request): JsonResponse
    {
        if (strlen($request->getContent()) > 512 * 1024) {
            abort(413, 'The connection request is too large.');
        }

        $key = (string) $request->header(PeerClient::HEADER_CONNECT_KEY, '');

        $validated = $request->validate([
            'node' => ['required', 'array'],
            'node.installation_id' => ['required', 'string', 'max:64'],
            'node.label' => ['required', 'string', 'max:120'],
            'node.url' => ['required', 'string', 'max:255'],
            'node.inventory' => ['required', 'array'],
            'secret' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
        ]);

        try {
            return response()->json($this->connect->acceptHandshake($key, $validated['node'], $validated['secret']));
        } catch (ConnectException $exception) {
            return response()->json([
                'ok' => false,
                'message' => $exception->getMessage(),
            ], $exception->status);
        }
    }

    public function approve(Request $request): JsonResponse
    {
        $peer = $this->verifiedPeer($request);

        $validated = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.databases' => ['present', 'array', 'max:200'],
            'permissions.databases.*' => ['string', 'max:64'],
            'permissions.folders' => ['present', 'array', 'max:200'],
            'permissions.folders.*' => ['string', 'max:255'],
            'permissions.share_env' => ['required', 'boolean'],
        ]);

        return response()->json($this->connect->receiveApproval($peer, $validated['permissions']));
    }

    public function state(Request $request): JsonResponse
    {
        $peer = $this->verifiedPeer($request);

        return response()->json($this->connect->statePayload($peer));
    }

    public function disconnect(Request $request): JsonResponse
    {
        $peer = $this->verifiedPeer($request);
        $this->connect->receiveDisconnect($peer);

        return response()->json(['ok' => true]);
    }

    public function sync(Request $request): JsonResponse
    {
        $peer = $this->verifiedPeer($request);

        if (strlen($request->getContent()) > 128 * 1024) {
            abort(413, 'The sync plan is too large.');
        }

        $validated = $request->validate([
            'plan' => ['required', 'array'],
        ]);

        try {
            return response()->json($this->sync->receivePlan($peer, $validated['plan']));
        } catch (ConnectException $exception) {
            return response()->json([
                'ok' => false,
                'message' => $exception->getMessage(),
            ], $exception->status);
        }
    }

    public function retry(Request $request): JsonResponse
    {
        $peer = $this->verifiedPeer($request);

        return response()->json($this->sync->receiveRetry($peer));
    }

    private function verifiedPeer(Request $request): ConnectPeer
    {
        $nodeId = (string) $request->header(PeerClient::HEADER_NODE, '');
        $timestamp = (string) $request->header(PeerClient::HEADER_TIMESTAMP, '');
        $signature = (string) $request->header(PeerClient::HEADER_SIGNATURE, '');

        if ($nodeId === '' || $timestamp === '' || $signature === '' || ! ctype_digit($timestamp)) {
            abort(401, 'Unauthorized peer request.');
        }

        if (abs(time() - (int) $timestamp) > 300) {
            abort(401, 'The peer request timestamp is out of range.');
        }

        $peer = ConnectPeer::query()->where('installation_id', $nodeId)->first();

        if ($peer === null) {
            abort(401, 'Unauthorized peer request.');
        }

        $expected = PeerClient::sign(
            $peer->peer_secret,
            $timestamp,
            $request->method(),
            $request->getPathInfo(),
            $request->getContent(),
        );

        if (! hash_equals($expected, $signature)) {
            abort(401, 'Unauthorized peer request.');
        }

        $peer->forceFill(['last_seen_at' => now()])->save();

        return $peer;
    }
}
