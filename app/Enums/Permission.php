<?php

namespace App\Enums;

/**
 * The permissions of the application. Their values are the permission names stored by spatie/laravel-permission,
 * in "{group}.{action}" form; PermissionSeeder writes them to the database.
 */
enum Permission: string
{
    case UsersView = 'users.view';
    case UsersCreate = 'users.create';
    case UsersUpdate = 'users.update';
    case UsersDelete = 'users.delete';

    case RolesView = 'roles.view';
    case RolesCreate = 'roles.create';
    case RolesUpdate = 'roles.update';
    case RolesDelete = 'roles.delete';

    case SubscribersView = 'subscribers.view';
    case SubscribersCreate = 'subscribers.create';
    case SubscribersUpdate = 'subscribers.update';
    case SubscribersDelete = 'subscribers.delete';
    case SubscribersExport = 'subscribers.export';

    case ListsView = 'lists.view';
    case ListsCreate = 'lists.create';
    case ListsUpdate = 'lists.update';
    case ListsDelete = 'lists.delete';

    case FieldsView = 'fields.view';
    case FieldsCreate = 'fields.create';
    case FieldsUpdate = 'fields.update';
    case FieldsDelete = 'fields.delete';

    case SegmentsView = 'segments.view';
    case SegmentsCreate = 'segments.create';
    case SegmentsUpdate = 'segments.update';
    case SegmentsDelete = 'segments.delete';

    case FormsView = 'forms.view';
    case FormsCreate = 'forms.create';
    case FormsUpdate = 'forms.update';
    case FormsDelete = 'forms.delete';

    case CampaignsView = 'campaigns.view';
    case CampaignsCreate = 'campaigns.create';
    case CampaignsUpdate = 'campaigns.update';
    case CampaignsSend = 'campaigns.send';
    case CampaignsDelete = 'campaigns.delete';

    case ApiTokensView = 'api_tokens.view';
    case ApiTokensCreate = 'api_tokens.create';
    case ApiTokensDelete = 'api_tokens.delete';

    case WebhooksView = 'webhooks.view';
    case WebhooksCreate = 'webhooks.create';
    case WebhooksUpdate = 'webhooks.update';
    case WebhooksDelete = 'webhooks.delete';

    case AiAppsView = 'ai_apps.view';
    case AiAppsRevoke = 'ai_apps.revoke';

    case SettingsView = 'settings.view';
    case SettingsUpdate = 'settings.update';

    /**
     * The group the permission belongs to, e.g. "users".
     */
    public function group(): string
    {
        return explode('.', $this->value)[0];
    }

    /**
     * The translated name of the permission.
     */
    public function label(): string
    {
        return __('permissions.actions.'.explode('.', $this->value)[1]);
    }

    /**
     * Every permission, keyed by its group.
     *
     * @return array<string, list<self>>
     */
    public static function grouped(): array
    {
        $groupedPermissions = [];

        foreach (self::cases() as $permission) {
            $groupedPermissions[$permission->group()][] = $permission;
        }

        return $groupedPermissions;
    }

    /**
     * The values of every permission.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
