<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Privacy Policy - {{ config('app.name', 'Server Panel') }}</title>
    <style>
        :root { color-scheme: light; }
        body { margin: 0; font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif; line-height: 1.7; color: #1f2937; background: #f8fafc; }
        .wrap { max-width: 860px; margin: 0 auto; padding: 40px 20px 64px; }
        .card { background: #ffffff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 32px; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
        h1 { margin: 0 0 8px; font-size: 2rem; line-height: 1.2; color: #111827; }
        .meta { margin: 0 0 28px; color: #6b7280; font-size: 0.95rem; }
        h2 { margin: 28px 0 10px; font-size: 1.2rem; color: #111827; }
        p { margin: 0 0 14px; }
        ul { margin: 0 0 14px 20px; padding: 0; }
        li { margin: 6px 0; }
        a { color: #2563eb; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .footer { margin-top: 28px; padding-top: 18px; border-top: 1px solid #e5e7eb; font-size: 0.95rem; color: #6b7280; }
        .links { margin-top: 10px; }
        .links a { margin-right: 16px; }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="card">
            <h1>Privacy Policy</h1>
            <p class="meta">Last updated: {{ now()->format('F j, Y') }}</p>

            <p>This Privacy Policy explains how {{ config('app.name', 'Server Panel') }} ("we", "us", or "our") collects, uses, and protects information when you use this application.</p>

            <h2>1. Information We Collect</h2>
            <p>We may collect information necessary to operate the service, including:</p>
            <ul>
                <li>Account information such as name, email address, and login credentials.</li>
                <li>Server and usage data needed to provide panel features (such as site, backup, and service management activity).</li>
                <li>Technical data such as IP address, browser type, and access logs for security and troubleshooting.</li>
            </ul>

            <h2>2. How We Use Information</h2>
            <p>We use collected information to:</p>
            <ul>
                <li>Provide, maintain, and improve the application.</li>
                <li>Authenticate users and secure accounts.</li>
                <li>Monitor system health, prevent abuse, and troubleshoot issues.</li>
                <li>Communicate important service-related notices.</li>
            </ul>

            <h2>3. Data Sharing</h2>
            <p>We do not sell your personal information. We may share information only when necessary to operate the service (for example, with infrastructure or backup providers you configure) or when required by law.</p>

            <h2>4. Data Security</h2>
            <p>We take reasonable technical and organizational measures to protect your information. However, no method of transmission or storage is completely secure, and we cannot guarantee absolute security.</p>

            <h2>5. Data Retention</h2>
            <p>We retain information for as long as needed to provide the service, comply with legal obligations, resolve disputes, and enforce agreements.</p>

            <h2>6. Your Choices</h2>
            <p>You may request access to, correction of, or deletion of your account information by contacting the administrator of this service.</p>

            <h2>7. Changes to This Policy</h2>
            <p>We may update this Privacy Policy from time to time. Changes will be posted on this page with an updated revision date.</p>

            <h2>8. Contact</h2>
            <p>If you have questions about this Privacy Policy, please contact the service administrator.</p>

            <div class="footer">
                <div class="links">
                    <a href="{{ route('legal.privacy') }}">Privacy Policy</a>
                    <a href="{{ route('legal.terms') }}">Terms of Service</a>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
