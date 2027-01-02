<div class="panel-stack">
    <div class="panel-notice panel-notice--warning">
        <p class="panel-notice-title">Keep this URL secret</p>
        <p>Anyone with this URL can trigger a deploy for <strong>{{ $domain->domain }}</strong>. Add it as a GitHub or GitLab push webhook; optional HMAC signature uses the token as the secret (X-Hub-Signature-256).</p>
    </div>

    <label class="panel-field">
        <span class="panel-label">Webhook URL (POST)</span>
        <textarea readonly rows="3" class="panel-input panel-mono">{{ $url }}</textarea>
    </label>

    <table class="panel-table">
        <tbody>
            <tr><th style="width:170px">Auto-deploy</th><td>{{ $domain->auto_deploy_enabled ? 'Enabled' : 'Disabled' }}</td></tr>
            <tr><th>Branch filter</th><td>{{ filled($domain->deploy_branch) ? $domain->deploy_branch : 'Any branch' }}</td></tr>
        </tbody>
    </table>

    <p class="panel-subtle">Enable auto-deploy and set the branch on the domain edit page (Deploy section). The scheduler runs the deploy command within a minute.</p>
</div>
