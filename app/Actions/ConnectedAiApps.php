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
 * The AI apps (Claude, ChatGPT) the users connected to the MCP server, and taking their access away. An app stays
 * connected while it holds an access token that is still valid, or a refresh token to get a new one with.
 */
class ConnectedAiApps
{
    /**
     * The apps the user connected, by name.
     *
     * @return Collection<int, array{user_id: int, user_name: string, user_email: string, client_id: string, name: string, verified_host: string|null, connected_at: CarbonImmutable}>
     */
    public function of(User $user): Collection
    {
        return $this->connections($user->tokens()->getQuery());
    }

    /**
     * The apps every user connected (Integrations → AI apps), by name and user.
     *
     * @return Collection<int, array{user_id: int, user_name: string, user_email: string, client_id: string, name: string, verified_host: string|null, connected_at: CarbonImmutable}>
     */
    public function everyone(): Collection
    {
        return $this->connections(Passport::token()->newQuery());
    }

    /**
     * Take the access of one app away: its access and refresh tokens, and the codes it has not exchanged yet, are
     * revoked, so its next call is refused and it has to be connected again.
     */
    public function revoke(User $user, string $clientId): void
    {
        $this->revokeAccess($user, $clientId);
    }

    /**
     * Take the access of every app of the user away, e.g. when their password changes: an app someone connected with
     * a stolen password loses its access with the old password.
     */
    public function revokeAll(User $user): void
    {
        $this->revokeAccess($user, null);
    }

    private function revokeAccess(User $user, ?string $clientId): void
    {
        $user->tokens()->with('refreshToken')
            ->when($clientId, fn (Builder $query, string $clientId) => $query->where('client_id', $clientId))
            ->where('revoked', false)
            ->get()
            ->each(function (Token $token): void {
                $token->revoke();
                $token->refreshToken?->revoke();
            });

        Passport::authCode()->newQuery()
            ->where('user_id', $user->getKey())
            ->when($clientId, fn (Builder $query, string $clientId) => $query->where('client_id', $clientId))
            ->where('revoked', false)
            ->update(['revoked' => true]);
    }

    /**
     * The connections (a user and an app) among the tokens: connected since the first token the app got for the user,
     * even if it was renewed since. verified_host is the host of the app's metadata document, if it identified itself
     * with one (see ResolveClientMetadataDocument).
     *
     * @param  Builder<Token>  $tokens
     * @return Collection<int, array{user_id: int, user_name: string, user_email: string, client_id: string, name: string, verified_host: string|null, connected_at: CarbonImmutable}>
     */
    private function connections(Builder $tokens): Collection
    {
        $active = $this->active(clone $tokens)->select(['user_id', 'client_id'])->distinct()->toBase()->get();

        if ($active->isEmpty()) {
            return collect();
        }

        $clients = Passport::client()->newQuery()->whereIn('id', $active->pluck('client_id')->unique())->get()->keyBy('id');
        $users = User::query()->whereIn('id', $active->pluck('user_id')->unique())->get(['id', 'name', 'email'])->keyBy('id');

        $connectedAt = (clone $tokens)
            ->whereIn('client_id', $active->pluck('client_id')->unique())
            ->whereIn('user_id', $active->pluck('user_id')->unique())
            ->groupBy('user_id', 'client_id')
            ->selectRaw('user_id, client_id, min(created_at) as connected_at')
            ->toBase()
            ->get()
            ->keyBy(fn (object $row): string => $row->user_id.'|'.$row->client_id);

        return $active
            ->filter(fn (object $row): bool => $users->has($row->user_id) && $clients->has($row->client_id))
            ->map(function (object $row) use ($users, $clients, $connectedAt): array {
                $user = $users->get($row->user_id);
                $client = $clients->get($row->client_id);
                $metadataDocumentUrl = $client->getAttribute('metadata_document_url');

                return [
                    'user_id' => (int) $row->user_id,
                    'user_name' => (string) $user->name,
                    'user_email' => (string) $user->email,
                    'client_id' => (string) $row->client_id,
                    'name' => (string) $client->name,
                    'verified_host' => is_string($metadataDocumentUrl) ? (string) parse_url($metadataDocumentUrl, PHP_URL_HOST) : null,
                    'connected_at' => Date::parse($connectedAt->get($row->user_id.'|'.$row->client_id)?->connected_at),
                ];
            })
            ->sortBy([['name', 'asc'], ['user_name', 'asc']])
            ->values();
    }

    /**
     * Only the tokens that are not revoked and still valid, or that have a valid refresh token.
     *
     * @param  Builder<Token>  $tokens
     * @return Builder<Token>
     */
    private function active(Builder $tokens): Builder
    {
        return $tokens
            ->where('revoked', false)
            ->where(fn (Builder $query) => $query
                ->where('expires_at', '>', now())
                ->orWhereHas('refreshToken', fn (Builder $refreshTokens) => $refreshTokens->where('revoked', false)->where('expires_at', '>', now())));
    }
}
