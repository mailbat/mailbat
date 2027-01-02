<?php

namespace App\Enums;

/**
 * The settings that can be edited on the system settings page. Their values are the setting names ("{group}.{key}")
 * the Setting model stores them under; the page shows one tab per group, in the order of the cases.
 */
enum SettingField: string
{
    /**
     * The addresses Claude and ChatGPT send the user back to after the consent screen.
     */
    public const array DEFAULT_MCP_REDIRECT_DOMAINS = ['https://claude.ai', 'https://claude.com', 'https://chatgpt.com'];

    case SiteName = 'site.name';
    case SiteUrl = 'site.url';
    case SiteContactEmail = 'site.contact_email';
    case SitePrivacyPolicyUrl = 'site.privacy_policy_url';
    case SiteTimezone = 'site.timezone';

    case MailHost = 'mail.host';
    case MailPort = 'mail.port';
    case MailEncryption = 'mail.encryption';
    case MailUsername = 'mail.username';
    case MailPassword = 'mail.password';
    case MailFromAddress = 'mail.from_address';
    case MailFromName = 'mail.from_name';

    case FooterCompanyName = 'footer.company_name';
    case FooterAddress = 'footer.address';
    case FooterDetails = 'footer.details';

    case SendingPerMinute = 'sending.per_minute';
    case SendingPerHour = 'sending.per_hour';

    case TrackingOpens = 'tracking.opens';
    case TrackingMachineFilter = 'tracking.machine_filter';

    case BouncesMailgunSigningKey = 'bounces.mailgun_signing_key';
    case BouncesSendgridVerificationKey = 'bounces.sendgrid_verification_key';
    case BouncesReturnPath = 'bounces.return_path';
    case BouncesMailboxProtocol = 'bounces.mailbox_protocol';
    case BouncesMailboxHost = 'bounces.mailbox_host';
    case BouncesMailboxPort = 'bounces.mailbox_port';
    case BouncesMailboxEncryption = 'bounces.mailbox_encryption';
    case BouncesMailboxUsername = 'bounces.mailbox_username';
    case BouncesMailboxPassword = 'bounces.mailbox_password';

    case RetentionWebhookDeliveries = 'retention.webhook_deliveries';
    case RetentionBounceEvents = 'retention.bounce_events';
    case RetentionSubscriberImports = 'retention.subscriber_imports';
    case RetentionFailedJobs = 'retention.failed_jobs';
    case RetentionTransactionalMessages = 'retention.transactional_messages';

    case BackupsDaily = 'backups.daily';
    case BackupsKeep = 'backups.keep';
    case BackupsOffsite = 'backups.offsite';
    case BackupsOffsiteKeep = 'backups.offsite_keep';

    case StorageS3Endpoint = 'storage.s3_endpoint';
    case StorageS3Region = 'storage.s3_region';
    case StorageS3Bucket = 'storage.s3_bucket';
    case StorageS3Prefix = 'storage.s3_prefix';
    case StorageS3AccessKey = 'storage.s3_access_key';
    case StorageS3SecretKey = 'storage.s3_secret_key';
    case StorageS3PathStyle = 'storage.s3_path_style';

    case MediaStorage = 'media.storage';
    case MediaS3Bucket = 'media.s3_bucket';
    case MediaPublicUrl = 'media.public_url';

    case McpClients = 'mcp.clients';
    case McpRedirectDomains = 'mcp.redirect_domains';

    /**
     * The group the setting belongs to, e.g. "site".
     */
    public function group(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    /**
     * The key of the setting within its group, e.g. "name".
     */
    public function key(): string
    {
        return explode('.', $this->value, 2)[1];
    }

    public function label(): string
    {
        return __("system_settings.fields.{$this->group()}.{$this->key()}.label");
    }

    /**
     * The help text shown under the input, if any.
     */
    public function help(): ?string
    {
        $translationKey = "system_settings.fields.{$this->group()}.{$this->key()}.help";

        $help = __($translationKey);

        return is_string($help) && $help !== $translationKey ? $help : null;
    }

    /**
     * The kind of input: text, textarea, email, url, number, password or select.
     */
    public function inputType(): string
    {
        return match ($this) {
            self::SiteContactEmail, self::MailFromAddress, self::BouncesReturnPath => 'email',
            self::SiteUrl, self::SitePrivacyPolicyUrl, self::StorageS3Endpoint, self::MediaPublicUrl => 'url',
            self::MailPort, self::SendingPerMinute, self::SendingPerHour, self::RetentionWebhookDeliveries,
            self::RetentionBounceEvents, self::RetentionSubscriberImports, self::RetentionFailedJobs, self::RetentionTransactionalMessages,
            self::BackupsKeep, self::BackupsOffsiteKeep, self::BouncesMailboxPort => 'number',
            self::MailPassword, self::BouncesMailboxPassword, self::StorageS3SecretKey => 'password',
            self::MailEncryption, self::SiteTimezone, self::TrackingOpens, self::TrackingMachineFilter, self::BackupsDaily, self::BouncesMailboxProtocol,
            self::BouncesMailboxEncryption, self::BackupsOffsite, self::StorageS3PathStyle, self::MediaStorage, self::McpClients => 'select',
            self::FooterAddress, self::FooterDetails, self::McpRedirectDomains => 'textarea',
            default => 'text',
        };
    }

    /**
     * Whether the value is a secret: stored encrypted and never sent back to the browser.
     */
    public function isEncrypted(): bool
    {
        return in_array($this, [self::MailPassword, self::BouncesMailgunSigningKey, self::BouncesSendgridVerificationKey, self::BouncesMailboxPassword, self::StorageS3SecretKey], true);
    }

    /**
     * The choices of a select input, value => label.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return match ($this) {
            self::MailEncryption, self::BouncesMailboxEncryption => [
                'tls' => 'TLS',
                'ssl' => 'SSL',
                'none' => __('system_settings.options.none'),
            ],
            self::MediaStorage => [
                'local' => __('system_settings.options.media_local'),
                's3' => __('system_settings.options.media_s3'),
            ],
            self::McpClients => [
                'any' => __('system_settings.options.mcp_any'),
                'restricted' => __('system_settings.options.mcp_restricted'),
            ],
            self::BouncesMailboxProtocol => [
                'disabled' => __('system_settings.options.disabled'),
                'imap' => 'IMAP',
                'pop3' => 'POP3',
            ],
            self::TrackingOpens, self::TrackingMachineFilter, self::BackupsDaily, self::BackupsOffsite, self::StorageS3PathStyle => [
                'enabled' => __('system_settings.options.enabled'),
                'disabled' => __('system_settings.options.disabled'),
            ],
            self::SiteTimezone => array_combine(\DateTimeZone::listIdentifiers(), \DateTimeZone::listIdentifiers()),
            default => [],
        };
    }

    /**
     * The value used while the setting is not stored.
     */
    public function default(): mixed
    {
        return match ($this) {
            self::SiteName => config('app.name'),
            self::SiteUrl => config('app.url'),
            self::SiteTimezone => 'Europe/Budapest',
            self::TrackingOpens, self::TrackingMachineFilter, self::BackupsDaily => 'enabled',
            self::BackupsKeep => 7,
            self::BackupsOffsite, self::StorageS3PathStyle => 'disabled',
            self::BackupsOffsiteKeep => 30,
            self::MediaStorage => 'local',
            self::StorageS3Region => 'us-east-1',
            self::MailPort => 587,
            self::MailEncryption => 'tls',
            self::BouncesMailboxProtocol => 'disabled',
            self::BouncesMailboxEncryption => 'ssl',
            self::RetentionWebhookDeliveries, self::RetentionFailedJobs, self::RetentionTransactionalMessages => 30,
            self::RetentionSubscriberImports => 90,
            self::RetentionBounceEvents => 365,
            self::McpClients => 'any',
            self::McpRedirectDomains => implode("\n", self::DEFAULT_MCP_REDIRECT_DOMAINS),
            default => null,
        };
    }

    /**
     * @return list<mixed>
     */
    public function rules(): array
    {
        return match ($this) {
            self::SiteName => ['required', 'string', 'max:255'],
            self::SiteUrl, self::SitePrivacyPolicyUrl => ['nullable', 'url', 'max:255'],
            self::SiteContactEmail, self::MailFromAddress, self::BouncesReturnPath => ['nullable', 'email', 'max:255'],
            self::MailPort, self::BouncesMailboxPort => ['nullable', 'integer', 'between:1,65535'],
            self::SendingPerMinute, self::SendingPerHour => ['nullable', 'integer', 'between:1,1000000'],
            self::RetentionWebhookDeliveries, self::RetentionBounceEvents, self::RetentionSubscriberImports,
            self::RetentionFailedJobs, self::RetentionTransactionalMessages => ['nullable', 'integer', 'between:1,36500'],
            self::MailEncryption, self::TrackingOpens, self::TrackingMachineFilter, self::BackupsDaily, self::BouncesMailboxProtocol,
            self::BouncesMailboxEncryption, self::BackupsOffsite, self::StorageS3PathStyle, self::MediaStorage, self::McpClients => ['required', 'in:'.implode(',', array_keys($this->options()))],
            self::McpRedirectDomains => ['nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                foreach (self::lines((string) $value) as $line) {
                    if (! self::isRedirectOrigin($line)) {
                        $fail(__('system_settings.mcp.invalid_domain', ['domain' => $line]));

                        return;
                    }
                }
            }],
            self::BackupsKeep, self::BackupsOffsiteKeep => ['required', 'integer', 'between:1,365'],
            self::StorageS3Endpoint => ['nullable', 'url:https,http', 'max:255'],
            self::StorageS3Region => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            self::StorageS3Bucket, self::MediaS3Bucket => ['nullable', 'string', 'max:63', 'regex:/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/'],
            self::MediaPublicUrl => ['nullable', 'url:https,http', 'max:255'],
            self::StorageS3Prefix => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._\/-]*$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            self::StorageS3SecretKey => ['nullable', 'string', 'max:1000'],
            self::SiteTimezone => ['required', 'timezone:all'],
            self::MailPassword, self::BouncesMailgunSigningKey, self::BouncesSendgridVerificationKey,
            self::BouncesMailboxPassword => ['nullable', 'string', 'max:1000'],
            self::FooterAddress, self::FooterDetails => ['nullable', 'string', 'max:500'],
            default => ['nullable', 'string', 'max:255'],
        };
    }

    /**
     * Turn the validated input into the value to store: empty strings become null, numbers become integers.
     */
    public function normalize(mixed $input): mixed
    {
        if (is_string($input)) {
            $input = $this === self::McpRedirectDomains
                ? implode("\n", array_unique(self::lines($input)))
                : trim($input);
        }

        if ($input === '' || is_null($input)) {
            return null;
        }

        return $this->inputType() === 'number' ? (int) $input : $input;
    }

    /**
     * Every field, keyed by its group.
     *
     * @return array<string, list<self>>
     */
    public static function grouped(): array
    {
        $groupedFields = [];

        foreach (self::cases() as $field) {
            $groupedFields[$field->group()][] = $field;
        }

        return $groupedFields;
    }

    /**
     * The non-empty, trimmed lines of a text.
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/\R/', $text) ?: []), fn (string $line): bool => $line !== ''));
    }

    /**
     * Whether the text is an http(s) origin a redirect address may start with: a scheme and a host, an optional port,
     * nothing else, e.g. https://claude.ai or http://localhost.
     */
    public static function isRedirectOrigin(string $text): bool
    {
        return preg_match('~^https?://(\[[0-9a-f:]+\]|[a-z0-9]([a-z0-9.-]*[a-z0-9])?)(:\d{1,5})?/?$~i', $text) === 1;
    }
}
