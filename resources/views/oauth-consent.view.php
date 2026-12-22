<?php
use function Tempest\Intl\translate;
use function Tempest\Support\Filesystem\read_file;
$__css = read_file(\Tempest\Container\get(\Lapis\Paths::class)->package('resources/views/_theme.css'));
$__lang = \Tempest\Container\get(\Lapis\LapisConfig::class)->locale;
?>
<!DOCTYPE html>
<html :lang="$__lang">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ translate('lapis.mcp.oauth_title') }} – Lapis</title>
    <style>{!! $__css !!}
    .scope-box { border: 1px solid var(--border, #e5e7eb); border-radius: 8px; padding: 12px 14px; margin: 14px 0; font-size: .92rem; }
    .scope-box label { display: flex; align-items: flex-start; gap: 8px; margin: 6px 0; cursor: pointer; font-weight: 500; }
    .scope-box small { display: block; opacity: .78; font-weight: 400; margin-top: 2px; }
    .btn-ghost { background: transparent; border: 1px solid currentColor; opacity: .75; }
    </style>
</head>
<body>
<main class="side">
    <div class="mark"><span class="stone" aria-hidden="true"></span>Lapis</div>
    <h1>{{ translate('lapis.mcp.oauth_heading', client: $clientName) }}</h1>
    <p class="sub">{{ translate('lapis.mcp.oauth_signed_in_as', name: $user['name'], email: $user['email'], role: $user['role']) }}</p>
    <form method="post" :action="$prefix . '/oauth/authorize'">
        <input type="hidden" name="csrf" :value="$csrf">
        <input type="hidden" name="response_type" value="code">
        <input type="hidden" name="client_id" :value="$clientId">
        <input type="hidden" name="redirect_uri" :value="$redirectUri">
        <input type="hidden" name="code_challenge" :value="$codeChallenge">
        <input type="hidden" name="code_challenge_method" value="S256">
        <input type="hidden" name="state" :value="$state" :if="$state !== ''">
        <input type="hidden" name="resource" :value="$resource" :if="$resource !== ''">

        <div class="scope-box" :if="! $forceReadOnly">
            <label>
                <input type="radio" name="scope" value="mcp:full" :checked="$scope === 'mcp:full'">
                <span>
                    {{ translate('lapis.mcp.scope_full_label') }}
                    <small>{{ translate('lapis.mcp.scope_full_help') }}</small>
                </span>
            </label>
            <label>
                <input type="radio" name="scope" value="mcp:read" :checked="$scope === 'mcp:read'">
                <span>
                    {{ translate('lapis.mcp.scope_read_label') }}
                    <small>{{ translate('lapis.mcp.scope_read_help') }}</small>
                </span>
            </label>
        </div>

        <div class="scope-box" :if="$forceReadOnly">
            <input type="hidden" name="scope" value="mcp:read">
            <strong>{{ translate('lapis.mcp.scope_read_label') }}</strong>
            <small>{{ translate('lapis.mcp.scope_read_help') }}</small>
        </div>

        <p class="sub" :if="$requireApproval && $user['role'] === 'editor'">{{ translate('lapis.mcp.approval_notice') }}</p>

        <div class="row">
            <button class="btn" type="submit" name="decision" value="allow">{{ translate('lapis.mcp.oauth_allow') }}</button>
            <button class="btn btn-ghost" type="submit" name="decision" value="deny">{{ translate('lapis.mcp.oauth_deny') }}</button>
        </div>
    </form>
</main>
</body>
</html>
