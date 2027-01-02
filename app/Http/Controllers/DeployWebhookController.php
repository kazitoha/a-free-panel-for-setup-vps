<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Services\Domains\DomainDeployer;
use App\Services\Support\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeployWebhookController extends Controller
{
    public function __invoke(Request $request, Domain $domain, string $token, DomainDeployer $deployer): JsonResponse
    {
        $expected = (string) $domain->deploy_webhook_token;

        if ($expected === '' || ! hash_equals($expected, $token)) {
            abort(404);
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if ($signature !== '') {
            $computed = 'sha256='.hash_hmac('sha256', $request->getContent(), $expected);

            if (! hash_equals($computed, $signature)) {
                return response()->json(['ok' => false, 'message' => 'Invalid webhook signature.'], 401);
            }
        }

        if (! $domain->auto_deploy_enabled) {
            return response()->json(['ok' => false, 'message' => 'Auto-deploy is disabled for this domain.'], 409);
        }

        if (trim((string) $domain->deploy_command) === '') {
            return response()->json(['ok' => false, 'message' => 'This domain has no deploy command configured.'], 422);
        }

        $branch = $domain->deploy_branch;

        if (filled($branch)) {
            $ref = (string) ($request->input('ref') ?: $request->input('branch') ?: '');

            if ($ref !== '' && basename($ref) !== $branch) {
                return response()->json([
                    'ok' => true,
                    'queued' => false,
                    'message' => 'Ignored: push is for '.basename($ref)." and this domain deploys {$branch}.",
                ]);
            }
        }

        $deployer->request($domain, 'webhook', app(ActivityLogger::class));

        app(ActivityLogger::class)->log(
            'domain.deploy.webhook',
            "Webhook triggered a deploy for {$domain->domain}",
            ['ref' => (string) ($request->input('ref') ?? ''), 'ip' => $request->ip()],
            subject: $domain,
            actor: 'webhook',
        );

        return response()->json([
            'ok' => true,
            'queued' => true,
            'domain' => $domain->domain,
            'status' => 'queued',
        ], 202);
    }
}
