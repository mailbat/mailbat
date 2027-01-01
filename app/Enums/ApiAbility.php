<?php

namespace App\Enums;

/**
 * What an API token may do. A token carries a list of these; the API checks the one an endpoint needs.
 */
enum ApiAbility: string
{
    case SubscribersRead = 'subscribers:read';
    case SubscribersWrite = 'subscribers:write';
    case SubscribersDelete = 'subscribers:delete';
    case ListsRead = 'lists:read';
    case TransactionalSend = 'tx:send';
    case CampaignsRead = 'campaigns:read';
    case CampaignsWrite = 'campaigns:write';
    case CampaignsSend = 'campaigns:send';
    case StatsRead = 'stats:read';

    public function label(): string
    {
        return __('api_tokens.abilities.'.str_replace(':', '_', $this->value));
    }

    /**
     * The values of every ability.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
