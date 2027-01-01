<?php

namespace App\Enums;

/**
 * Why an open or a click was taken for a machine instead of the recipient (see DetectMachineTraffic): the security
 * scanners of company mail servers (Microsoft Defender, Mimecast, Proofpoint and the like) follow every link of an
 * email seconds after it arrives, and Apple Mail Privacy Protection loads the images of every email in advance.
 */
enum MachineTrafficReason: string
{
    /**
     * The request came from a known scanner, a script or a bot, or told no browser at all.
     */
    case UserAgent = 'user_agent';

    /**
     * It came within seconds of the sending: quicker than a person opens the email.
     */
    case TooFast = 'too_fast';

    /**
     * Several links of the email were clicked within a few seconds, the way a scanner follows them.
     */
    case Burst = 'burst';

    /**
     * The image was loaded by Apple's mail servers (Mail Privacy Protection), not when the email was read.
     */
    case ApplePrivacy = 'apple_privacy';

    public function label(): string
    {
        return __('campaigns.machine_traffic.reasons.'.$this->value);
    }
}
