<?php

namespace App\Mail;

use App\Enums\EmailFormat;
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
use Throwable;

/**
 * One email of a campaign. Sent from the SendCampaignEmail job, so it is not queued itself.
 *
 * Every email carries an unsubscribe link and the sender's company details (see SenderDetails) in its footer, and in the List-Unsubscribe headers, so mail clients can offer
 * their own (one-click) unsubscribe button. The HTML ones also carry an invisible tracking image that tells when they
 * were opened, and their web links (except the unsubscribe link) lead through the click tracking route, which records
 * the click and redirects. A plain text email has neither.
 *
 * The content is put into its layout (see EmailLayout), or into the mail theme when there is none. An HTML email written
 * as a whole document gets neither, only the unsubscribe footer, as does the layout. A preview (see preview()) is rendered without a recipient: it tracks nothing. A test email (see
 * test()) is a preview sent to a colleague, its subject marked as a test.
 */
class CampaignMail extends Mailable
{
    use Queueable, SerializesModels;

    public Subscriber $subscriber;

    /**
     * Whether the email is a test sent from the editor: its subject is marked.
     */
    public bool $isTest = false;

    /**
     * Whether the merge tags show made-up data (see MergeTags::sample()): a preview without a subscriber picked.
     */
    public bool $usesSampleData = false;

    public function __construct(public CampaignEmail $campaignEmail, public ?CampaignRecipient $recipient)
    {
        $this->subscriber = $recipient->subscriber ?? new Subscriber;
    }

    /**
     * The email as the editor previews it: nothing is tracked and the unsubscribe link leads nowhere. The merge tags
     * show the data of the given subscriber, or made-up data without one.
     */
    public static function preview(CampaignEmail $email, ?Subscriber $subscriber = null): self
    {
        $mail = new self($email, null);
        $mail->subscriber = $subscriber ?? new Subscriber;
        $mail->usesSampleData = is_null($subscriber);

        return $mail;
    }

    /**
     * The preview rendered as an HTML document for a preview frame: a plain text email is shown preformatted, and a
     * message stands in for an email that cannot be rendered.
     */
    public static function previewDocument(CampaignEmail $email, ?Subscriber $subscriber = null): string
    {
        try {
            $rendered = self::preview($email, $subscriber)->render();
        } catch (Throwable $exception) {
            report($exception);

            return '<p style="font-family: sans-serif; color: #b91c1c;">'.e(__('campaigns.editor.preview_failed')).'</p>';
        }

        if ($email->format === EmailFormat::Text) {
            return '<pre style="margin: 0; padding: 24px; white-space: pre-wrap; font: 14px/1.6 ui-monospace, Menlo, monospace; color: #18181b;">'.e($rendered).'</pre>';
        }

        return $rendered;
    }

    /**
     * The email as a test sent from the editor: a preview with a marked subject.
     */
    public static function test(CampaignEmail $email, ?Subscriber $subscriber = null): self
    {
        $mail = self::preview($email, $subscriber);
        $mail->isTest = true;

        return $mail;
    }

    /**
     * The values of the merge tags of the subject and the content.
     */
    public function mergeTags(): MergeTags
    {
        return $this->usesSampleData ? MergeTags::sample() : MergeTags::forSubscriber($this->subscriber);
    }

    public function isPreview(): bool
    {
        return is_null($this->recipient);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: ($this->isTest ? __('campaigns.test_mail.subject_prefix').' ' : '').$this->mergeTags()->inText($this->campaignEmail->subjectFor($this->recipient)),
        );
    }

    public function content(): Content
    {
        $emailContent = new EmailContent($this->campaignEmail, $this->mergeTags());

        $data = [
            'contentText' => $emailContent->text(),
            'unsubscribeUrl' => $this->unsubscribeUrl(),
            'senderDetails' => SenderDetails::lines(),
            'openTrackingUrl' => $this->isPreview() || ! $this->campaignEmail->campaign->tracksOpensNow() ? null : URL::signedRoute('campaigns.track.open', $this->trackingParameters()),
        ];

        if ($this->campaignEmail->format === EmailFormat::Text) {
            return new Content(text: 'mail.campaign-text', with: $data);
        }

        if ($emailContent->isHtmlDocument()) {
            return new Content(
                text: 'mail.campaign-text',
                with: $data,
                htmlString: $this->trackLinks($this->withFooter($emailContent->html(), $data)),
            );
        }

        if ($layout = $this->campaignEmail->layoutToSendIn()) {
            return new Content(
                text: 'mail.campaign-text',
                with: $data,
                htmlString: $this->trackLinks($this->withFooter($layout->wrap($emailContent->html(), $this->mergeTags()), $data)),
            );
        }

        return new Content(
            markdown: 'mail.campaign',
            with: [...$data, 'contentHtml' => $this->forMarkdownTemplate($emailContent->html())],
        );
    }

    /**
     * The HTML is rendered from the template first, so every kind of link has become an <a href> by the time the
     * links are rewritten.
     *
     * @param  array<string, mixed>  $viewData
     */
    protected function buildMarkdownHtml($viewData): Closure
    {
        $render = parent::buildMarkdownHtml($viewData);

        return fn (array $data): HtmlString => new HtmlString($this->trackLinks((string) $render($data)));
    }

    /**
     * The text part is the plain text of the content with the unsubscribe link, not the Markdown template.
     *
     * @param  array<string, mixed>  $viewData
     */
    protected function buildMarkdownText($viewData): Closure
    {
        return fn (array $data): HtmlString => new HtmlString(view('mail.campaign-text', [...$data, ...$viewData])->render());
    }

    /**
     * Point the web links of the HTML at the click tracking route. The unsubscribe link is left as it is, so
     * unsubscribing does not count as a click; a preview is left as it is too.
     */
    public function trackLinks(string $html): string
    {
        if ($this->isPreview()) {
            return $html;
        }

        $unsubscribeUrl = $this->unsubscribeUrl();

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

    public function headers(): Headers
    {
        if ($this->isPreview()) {
            return new Headers;
        }

        return new Headers(
            text: [
                'List-Unsubscribe' => '<'.$this->unsubscribeUrl().'>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        );
    }

    private function unsubscribeUrl(): string
    {
        return $this->isPreview() ? '#' : $this->subscriber->unsubscribeUrl();
    }

    /**
     * HTML put into the Markdown template has to stay one HTML block for the Markdown parser, which ends a block at an
     * empty line (and would treat the rest as Markdown).
     */
    private function forMarkdownTemplate(string $html): HtmlString
    {
        $html = preg_replace('/\R[ \t]*(?=\R)/', '', trim($html)) ?? $html;

        return new HtmlString("<div>\n".$html."\n</div>");
    }

    /**
     * Put the unsubscribe footer (and the tracking image) at the end of a whole HTML document.
     *
     * @param  array<string, mixed>  $data
     */
    private function withFooter(string $document, array $data): string
    {
        $footer = view('mail.campaign-footer', $data)->render();
        $bodyEnd = strripos($document, '</body>');

        return $bodyEnd === false
            ? $document.$footer
            : substr($document, 0, $bodyEnd).$footer.substr($document, $bodyEnd);
    }

    /**
     * @return array{recipient: int|null, email: int}
     */
    private function trackingParameters(): array
    {
        return ['recipient' => $this->recipient?->id, 'email' => $this->campaignEmail->id];
    }
}
