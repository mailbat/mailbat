<?php

namespace App\Mail;

use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\Subscriber;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;

/**
 * One email of a campaign. Sent from the SendCampaignEmail job, so it is not queued itself.
 *
 * Every email carries an unsubscribe link in its footer and in the List-Unsubscribe headers, so mail clients can offer
 * their own (one-click) unsubscribe button, and an invisible tracking image that tells when it was opened. Its web
 * links (except the unsubscribe link) lead through the click tracking route, which records the click and redirects.
 */
class CampaignMail extends Mailable
{
    use Queueable, SerializesModels;

    public Subscriber $subscriber;

    public function __construct(public CampaignEmail $campaignEmail, public CampaignRecipient $recipient)
    {
        $this->subscriber = $recipient->subscriber;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->campaignEmail->subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.campaign',
            with: [
                'body' => $this->campaignEmail->body,
                'unsubscribeUrl' => $this->subscriber->unsubscribeUrl(),
                'openTrackingUrl' => URL::signedRoute('campaigns.track.open', $this->trackingParameters()),
            ],
        );
    }

    /**
     * The HTML is rendered from the body (written in Markdown or HTML) first, so every kind of link has become an
     * <a href> by the time the links are rewritten.
     *
     * @param  array<string, mixed>  $viewData
     */
    protected function buildMarkdownHtml($viewData): Closure
    {
        $render = parent::buildMarkdownHtml($viewData);

        return fn (array $data): HtmlString => new HtmlString($this->trackLinks((string) $render($data)));
    }

    /**
     * Point the web links of the HTML at the click tracking route. The unsubscribe link is left as it is, so
     * unsubscribing does not count as a click.
     */
    public function trackLinks(string $html): string
    {
        $unsubscribeUrl = $this->subscriber->unsubscribeUrl();

        return (string) preg_replace_callback(
            '~(<a\s[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2~is',
            function (array $match) use ($unsubscribeUrl): string {
                $url = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5);

                if (! preg_match('~^https?://~i', $url) || $url === $unsubscribeUrl) {
                    return $match[0];
                }

                $trackedUrl = URL::signedRoute('campaigns.track.click', [...$this->trackingParameters(), 'url' => $url]);

                return $match[1].$match[2].e($trackedUrl).$match[2];
            },
            $html,
        );
    }

    /**
     * @return array{recipient: int, email: int}
     */
    private function trackingParameters(): array
    {
        return ['recipient' => $this->recipient->id, 'email' => $this->campaignEmail->id];
    }

    public function headers(): Headers
    {
        return new Headers(
            text: [
                'List-Unsubscribe' => '<'.$this->subscriber->unsubscribeUrl().'>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        );
    }
}
