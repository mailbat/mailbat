{{--
    The consent screen of the MCP server's OAuth flow: the signed-in user lets an AI app (Claude, ChatGPT) use Mailbat
    in their name, or refuses it. Passport renders it with $client, $user, $scopes, $request and $authToken.
--}}
@php(\Laravel\Head\Facades\Head::title(__('mcp.authorize.title', ['name' => $client->name])))
<x-layouts::auth>
    <div class="flex flex-col gap-6">
        <div class="flex flex-col items-center gap-2 text-center">
            <flux:heading size="xl">{{ __('mcp.authorize.heading', ['name' => $client->name]) }}</flux:heading>
            <flux:text>{{ __('mcp.authorize.description', ['name' => $client->name]) }}</flux:text>
        </div>

        @php($metadataDocumentUrl = $client->getAttribute('metadata_document_url'))
        @if ($metadataDocumentUrl)
            <flux:callout icon="check-badge" color="green" data-test="client-verified">
                <flux:callout.text>{{ __('mcp.authorize.verified', ['host' => parse_url($metadataDocumentUrl, PHP_URL_HOST)]) }}</flux:callout.text>
            </flux:callout>
        @else
            <flux:callout icon="exclamation-triangle" color="amber" data-test="client-unverified">
                <flux:callout.text>{{ __('mcp.authorize.unverified') }}</flux:callout.text>
            </flux:callout>
        @endif

        <flux:callout icon="user">
            <flux:callout.heading>{{ __('mcp.authorize.signed_in_as') }}</flux:callout.heading>
            <flux:callout.text>{{ $user->name }} ({{ $user->email }})</flux:callout.text>
        </flux:callout>

        <flux:text class="text-sm">{{ __('mcp.authorize.revoke') }}</flux:text>

        @php($redirectUri = $request->query('redirect_uri', $client->redirect_uris[0] ?? null))
        @if ($redirectUri)
            <flux:text class="text-xs break-all">{{ __('mcp.authorize.redirect', ['uri' => $redirectUri]) }}</flux:text>
        @endif

        {{-- Passport accepts the auth token once: a second submission (a double click) would fail with 403 and hide the
             redirect of the first one, so only the first click of either button is sent. --}}
        <div class="flex gap-3" x-data="{ submitting: false }">
            <form method="POST" action="{{ route('passport.authorizations.deny') }}" class="flex-1" x-on:submit="submitting ? $event.preventDefault() : (submitting = true)">
                @csrf
                @method('DELETE')
                <input type="hidden" name="state" value="">
                <input type="hidden" name="client_id" value="{{ $client->id }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <flux:button type="submit" class="w-full" x-bind:disabled="submitting" data-test="deny-button">{{ __('mcp.authorize.deny') }}</flux:button>
            </form>

            <form method="POST" action="{{ route('passport.authorizations.approve') }}" class="flex-1" x-on:submit="submitting ? $event.preventDefault() : (submitting = true)">
                @csrf
                <input type="hidden" name="state" value="">
                <input type="hidden" name="client_id" value="{{ $client->id }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <flux:button type="submit" variant="primary" class="w-full" x-bind:disabled="submitting" data-test="approve-button">{{ __('mcp.authorize.approve') }}</flux:button>
            </form>
        </div>
    </div>
</x-layouts::auth>
