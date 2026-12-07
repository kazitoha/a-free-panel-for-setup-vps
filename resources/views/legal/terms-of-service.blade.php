<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Terms of Service - {{ config('app.name', 'Server Panel') }}</title>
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
            <h1>Terms of Service</h1>
            <p class="meta">Last updated: {{ now()->format('F j, Y') }}</p>

            <p>These Terms of Service ("Terms") govern your access to and use of {{ config('app.name', 'Server Panel') }} ("the Service"). By accessing or using the Service, you agree to these Terms.</p>

            <h2>1. Use of the Service</h2>
            <p>You may use the Service only for lawful purposes and in accordance with these Terms. You are responsible for all activity performed through your account.</p>

            <h2>2. Accounts and Security</h2>
            <ul>
                <li>You are responsible for maintaining the confidentiality of your login credentials.</li>
                <li>You must notify the administrator promptly of any unauthorized access or security breach.</li>
                <li>You must provide accurate information and keep your account details up to date.</li>
            </ul>

            <h2>3. Acceptable Use</h2>
            <p>You agree not to:</p>
            <ul>
                <li>Use the Service in any way that violates applicable laws or regulations.</li>
                <li>Attempt to gain unauthorized access to systems, data, or networks.</li>
                <li>Interfere with or disrupt the integrity or performance of the Service.</li>
                <li>Upload or distribute malicious code or harmful content.</li>
            </ul>

            <h2>4. Service Availability</h2>
            <p>We aim to keep the Service available and reliable, but we do not guarantee uninterrupted or error-free operation. The Service may be modified, suspended, or discontinued at any time.</p>

            <h2>5. Data and Backups</h2>
            <p>You are responsible for maintaining appropriate backups of your data and configurations. While the Service may provide backup features, we are not liable for data loss.</p>

            <h2>6. Disclaimer</h2>
            <p>The Service is provided on an "as is" and "as available" basis, without warranties of any kind, express or implied, to the extent permitted by law.</p>

            <h2>7. Limitation of Liability</h2>
            <p>To the maximum extent permitted by law, {{ config('app.name', 'Server Panel') }} and its administrators shall not be liable for any indirect, incidental, special, consequential, or punitive damages, or any loss of data, profits, or business arising from your use of the Service.</p>

            <h2>8. Changes to These Terms</h2>
            <p>We may update these Terms from time to time. Continued use of the Service after changes are posted constitutes acceptance of the updated Terms.</p>

            <h2>9. Contact</h2>
            <p>If you have questions about these Terms, please contact the service administrator.</p>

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
