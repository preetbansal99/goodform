@php($title = ['privacy' => 'Privacy', 'terms' => 'Pilot terms', 'help' => 'Help'][$document])
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · Goodform</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; font: 16px/1.65 system-ui, sans-serif; }
        main { width: min(100% - 3rem, 44rem); margin: 3rem auto; }
        h1, h2 { line-height: 1.25; }
        a { color: LinkText; }
    </style>
</head>
<body>
    <main>
        <a href="{{ route('app.goodform', absolute: false) }}">Back to Goodform</a>
        <h1>{{ $title }}</h1>
        @if($document === 'privacy')
            <p>This notice describes the Goodform pilot running on your Mac.</p>
            <h2>Workspace data</h2>
            <p>Goodform stores your workspace, drafts, approvals, uploaded media, and collected account data in its local services. Connected services such as Instagram send only the account data and metrics they make available to Goodform.</p>
            <h2>Connected services</h2>
            <p>Goodform sends authorization requests to the provider you choose. When you confirm generation in Brain Studio, Goodform sends the displayed brief to the connected AI provider. When you publish an approved post, Goodform sends the post and its media to the selected network.</p>
            <h2>Manage access</h2>
            <p>Use Channels to disconnect a social account and Brain Studio to disconnect a ChatGPT plan. You can also review and revoke Goodform’s access in the connected provider’s settings.</p>
        @elseif($document === 'terms')
            <p>Goodform is available here as a local pilot for testing your own workspace and connected accounts.</p>
            <h2>Account and content permissions</h2>
            <p>Use accounts you have permission to manage and content you have permission to publish. Connected services have their own terms for account access and publication.</p>
            <h2>Review and publishing</h2>
            <p>Goodform requires human approval before a post can be scheduled or sent. Confirm the destination, caption and media before you publish.</p>
            <h2>Software licenses</h2>
            <p>Software license notices are available from the Goodform menu under Open-Source Licenses.</p>
        @else
            <h2 id="channels">Connect a channel</h2>
            <p>Open Channels in Goodform and choose a network. If the network opens a sign-in page, authorize access there and use Return to Goodform to continue in the app.</p>
            @if(\App\Support\GoodformMacPilot::isLocal(request()))
                <h2 id="instagram-setup">Set up Instagram in Goodform for Mac</h2>
                <h3>1. Check your Meta developer account</h3>
                <ol>
                    <li>Open <a href="https://developers.facebook.com/" target="_blank" rel="noopener noreferrer">Meta for Developers</a> and click <strong>Get Started</strong> at the top right. Sign in with your Facebook account and complete developer registration if prompted. <a href="https://developers.facebook.com/documentation/development/register" target="_blank" rel="noopener noreferrer">Meta’s registration guide</a></li>
                    <li>Open <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener noreferrer">My Apps</a>. If you already have a Meta app for Goodform, open it. Under <strong>Use cases → Manage messaging &amp; content on Instagram → Customize</strong>, check the setup tab. On older dashboards, look under <strong>Instagram</strong> in the sidebar.</li>
                </ol>

                <h3>2. Follow the path shown in Meta</h3>
                <ul>
                    <li>
                        <strong>Meta says your Facebook account is too new.</strong> Open <a href="https://business.facebook.com/" target="_blank" rel="noopener noreferrer">Meta Business Suite</a> and check the business selector.
                        <ul>
                            <li>If your brand’s portfolio is listed, select it. If someone on your team manages it, ask them to invite you through <strong>Settings → People → Invite people</strong>.</li>
                            <li>If your brand has no portfolio, retry at the time shown by Meta. If Meta gives no time, wait a few hours. Sign in with the same account, choose <strong>Create a business portfolio</strong> in the selector, enter your business details and confirm the email from Meta.</li>
                        </ul>
                        <a href="https://business-auth.facebook.com/business/learn/lessons/introduction-meta-business-suite" target="_blank" rel="noopener noreferrer">Meta’s portfolio guide</a> · <a href="https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/errors" target="_blank" rel="noopener noreferrer">Meta’s guidance on new accounts</a>
                    </li>
                    <li><strong>My Apps is empty.</strong> In <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener noreferrer">My Apps</a>, choose <strong>Create App</strong>, select the <strong>Manage messaging &amp; content on Instagram</strong> use case, and use the business portfolio that owns the app. <a href="https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/get-started" target="_blank" rel="noopener noreferrer">Meta’s Unified Login setup</a></li>
                    <li><strong>You see API setup with Unified login.</strong> Follow the Unified Login instructions below. You can connect your Instagram Business or Creator account without linking a Facebook Page.</li>
                    <li><strong>You see API setup with Instagram login.</strong> Follow the existing Instagram Login instructions below. <a href="https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/migration-guide" target="_blank" rel="noopener noreferrer">Meta’s guide for existing apps</a></li>
                </ul>

                <h3 id="instagram-unified-setup">3. Connect with Unified Login</h3>
                <ol>
                    <li>In the <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener noreferrer">Meta App Dashboard</a>, open <strong>API setup with Unified login → Configure your app</strong>. Select your existing Instagram-compatible configuration or create one. Review its permissions and enable <strong>Instagram content publishing</strong> and <strong>Instagram insights</strong> for this pilot. <a href="https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/get-started#configuration" target="_blank" rel="noopener noreferrer">Meta’s configuration guide</a></li>
                    <li>Under <strong>Register a new redirect URL</strong>, paste the exact address below, then click <strong>Save</strong>. Meta accepts the IP address for this Mac pilot. <br><code>{{ \App\Services\Social\Meta\InstagramUnifiedLogin::redirectUrl() }}</code></li>
                    <li>Copy the <strong>Configuration ID</strong> from the selected configuration. In the same Meta app, open <strong>App settings → Basic</strong> for the <strong>App ID</strong> and <strong>App Secret</strong>.</li>
                    <li>In Goodform, open <a href="{{ route('app.workspace.channels', absolute: false) }}">Channels</a>, then <strong>Instagram setup → Unified Login</strong>. Enter all three values and click <strong>Save</strong>. Use the Goodform form for the secret. Goodform receives the access token during sign-in.</li>
                    <li>Click <strong>Connect to Instagram</strong> and choose <strong>Log in with Instagram</strong> in the browser. Choose your business portfolio and select the brand’s Instagram account. Approve the requested access, then click <strong>Return to Goodform</strong> and finish selecting your channel in the app.</li>
                    <li>If your browser shows a certificate warning on <strong>127.0.0.1:8947</strong>, pause at that screen. The Mac must trust the Goodform certificate for that address before you can safely finish sign-in.</li>
                </ol>
                <p>The Mac pilot can send a Reel directly from your Mac. Photos and other formats that Meta needs to fetch require a media address Meta can reach.</p>

                <h3>4. Connect with an existing direct Instagram setup</h3>
                <ol>
                    <li>If Meta asks you to add your brand’s account for testing, open <strong>App roles → Roles</strong> in the Meta app and add it as an Instagram Tester. Sign in to the brand account on <a href="https://www.instagram.com/" target="_blank" rel="noopener noreferrer">Instagram on the web</a>, then open <strong>Settings → Website permissions → Apps and websites → Tester Invites</strong> and accept the invite.</li>
                    <li>In Meta, open <strong>Instagram → API setup with Instagram login → Set up Instagram business login → Business login settings</strong>. Add the exact address below under <strong>OAuth redirect URIs</strong> and save. If Meta rejects it, pause and keep the exact error message so you can check what Meta requires. <a href="https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/business-login" target="_blank" rel="noopener noreferrer">Meta’s business login settings guide</a><br><code>{{ route('app.social.instagram.callback') }}</code></li>
                    <li>From those same Meta settings, copy the <strong>Instagram App ID</strong> and <strong>Instagram App Secret</strong>. In Goodform, open <a href="{{ route('app.workspace.channels', absolute: false) }}">Channels</a>, select <strong>Instagram setup → Existing Instagram Login</strong>, paste the two values into their matching fields, and click <strong>Save</strong>. Goodform gets the access token when you authorize the connection.</li>
                    <li>Click <strong>Connect to Instagram</strong>. Sign in as the brand in Instagram, allow the requested access, and return to Goodform. Follow any account selection prompt, then confirm the brand appears under <strong>Channels</strong>.</li>
                </ol>
                <h2 id="instagram-facebook-setup">Set up Instagram through Facebook</h2>
                <p>This option uses Facebook Login and requires a Facebook Page linked to your professional Instagram account. In the Meta app, check the following return address for the Facebook login method. <code>{{ route('app.social.instagram-facebook.callback') }}</code></p>
                <p>Your Goodform administrator can configure <code>FACEBOOK_CLIENT_ID</code> and <code>FACEBOOK_CLIENT_SECRET</code> locally for this connection method. Use direct Instagram login if you want to connect without a Facebook Page.</p>
            @endif
            <h2 id="media">Prepare media for publishing</h2>
            <p>Choose the destination and post format in the composer before attaching media. Goodform shows the limits for that format where you add attachments.</p>
            <h2 id="assistants">Use ChatGPT in Brain Studio</h2>
            <p>Open Brain Studio and choose Continue with ChatGPT to connect your plan. A brief is sent only after you review it and confirm generation.</p>
            <p><a href="{{ route('goodform.legal.privacy', absolute: false) }}">Privacy</a> · <a href="{{ route('goodform.legal.terms', absolute: false) }}">Terms</a></p>
        @endif
    </main>
</body>
</html>
