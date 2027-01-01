<?php

namespace App\Actions\BounceMailbox;

use App\Enums\SettingField;
use App\Models\Setting;
use RuntimeException;

/**
 * Connects to the bounce mailbox of the system settings (Bounces tab) and logs in.
 */
class OpenBounceMailbox
{
    /**
     * Whether a mailbox is set up: a protocol, a server and a username.
     */
    public static function isConfigured(): bool
    {
        return in_array(Setting::getValue(SettingField::BouncesMailboxProtocol->value), ['imap', 'pop3'], true)
            && filled(Setting::getValue(SettingField::BouncesMailboxHost->value))
            && filled(Setting::getValue(SettingField::BouncesMailboxUsername->value));
    }

    public function __invoke(): MailboxConnection
    {
        if (! self::isConfigured()) {
            throw new RuntimeException('No bounce mailbox is set up.');
        }

        $protocol = (string) Setting::getValue(SettingField::BouncesMailboxProtocol->value);
        $encryption = (string) Setting::getValue(SettingField::BouncesMailboxEncryption->value, SettingField::BouncesMailboxEncryption->default());
        $port = (int) (Setting::getValue(SettingField::BouncesMailboxPort->value) ?? self::defaultPort($protocol, $encryption));

        $connection = $protocol === 'pop3' ? new Pop3Connection(new MailboxSocket) : new ImapConnection(new MailboxSocket);
        $connection->open(
            (string) Setting::getValue(SettingField::BouncesMailboxHost->value),
            $port,
            $encryption,
            (string) Setting::getValue(SettingField::BouncesMailboxUsername->value),
            (string) Setting::getValue(SettingField::BouncesMailboxPassword->value, ''),
        );

        return $connection;
    }

    /**
     * The usual port: 993 / 143 for IMAP, 995 / 110 for POP3, with implicit TLS or without.
     */
    public static function defaultPort(string $protocol, string $encryption): int
    {
        if ($protocol === 'pop3') {
            return $encryption === 'ssl' ? 995 : 110;
        }

        return $encryption === 'ssl' ? 993 : 143;
    }
}
