<?php

namespace App\Actions;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * The AI apps (Claude, ChatGPT) a user connected to the MCP server, and taking their access away. An app stays
 * connected while it holds an access token that is still valid, or a refresh token to get a new one with.
 */
class ConnectedAiApps
{
    /**
     * @return Collection<int, array{client_id: string, name: string, connected_at: CarbonImmutable}>
     */
    public function of(User $user): Collection
    {
        $connectedClientIds = $this->activeTokens($user)->distinct()->pluck('client_id');
        $names = Passport::client()->newQuery()->whereIn('id', $connectedClientIds)->pluck('name', 'id');

        // Connected since the first token the app got, even if it was renewed since.
        return $user->tokens()->getQuery()
            ->whereIn('client_id', $connectedClientIds)
            ->groupBy('client_id')
            ->selectRaw('client_id, min(created_at) as connected_at')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'client_id' => (string) $row->client_id,
                'name' => (string) $names->get($row->client_id),
                'connected_at' => Date::parse($row->connected_at),
            ])
            ->sortBy('name')
            ->values();
    }

    /**
     * Revoke the app's access and refresh tokens: its next call is refused, and it has to be approved again.
     */
    public function revoke(User $user, string $clientId): void
    {
        $user->tokens()->with('refreshToken')->where('client_id', $clientId)->where('revoked', false)->get()
            ->each(function (Token $token): void {
                $token->revoke();
                $token->refreshToken?->revoke();
            });
    }

    /**
     * @return Builder<Token>
     */
    private function activeTokens(User $user): Builder
    {
        return $user->tokens()->getQuery()
            ->where('revoked', false)
            ->where(fn (Builder $query) => $query
                ->where('expires_at', '>', now())
                ->orWhereHas('refreshToken', fn (Builder $refreshTokens) => $refreshTokens->where('revoked', false)->where('expires_at', '>', now())));
    }
}
