<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\ConsentSource;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

/**
 * The record of consent of a membership an AI app creates: a user of the application put the subscriber on the list,
 * through the app they connected, e.g. "Anna Kovács (Claude)". The address of the request is the AI app's server,
 * not the user's, so none is kept.
 */
trait RecordsConsent
{
    /**
     * @return array{source: string, source_name: string|null, ip_address: string|null}
     */
    protected function membership(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->token();
        $appName = $token instanceof AccessToken ? Passport::client()->newQuery()->whereKey($token->oauth_client_id)->value('name') : null;

        return ConsentSource::Admin->membership(is_string($appName) ? "{$user->name} ({$appName})" : $user->name);
    }
}
