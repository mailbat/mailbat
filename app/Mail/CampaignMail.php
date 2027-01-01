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
 * Every email starts with a link that opens it in a browser (see inBrowser()), and carries an unsubscribe link and the sender's company details (see SenderDetails) in its footer, and in the List-Unsubscribe headers, so mail clients can offer
 * their own (one-click) unsubscribe button. The HTML ones also carry an invisible tracking image that tells when they
 * were opened, and their web links (except the browser and the unsubscribe links) lead through the click tracking route, which records
 * the click and redirects. A plain text email has neither.
 *
 * The content is put into its layout (see EmailLayout), or into the mail theme when there is none. An HTML email written
 * as a whole document gets neither, only the unsubscribe footer, as does the layout. A preview (see preview()) is rendered without a recipient: it tracks nothing. A test email (see
 * test()) is a preview sent to a colleague, its subject marked as a test.
 */
class CampaignMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * The Content Security Policy of an email shown as a page of its own (in the browser or in the archive), the one
     * of a mail client: no scripts, no forms and no frames, while images, styles and fonts may come from anywhere,
     * as in the inbox.
     */
    public const string BROWSER_CONTENT_SECURITY_POLICY = "default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; "
        ."font-src * data:; media-src *; form-action 'none'; base-uri 'none'; frame-ancestors 'none'";

    public Subscriber $subscriber;

    /**
     * Whether the email is a test sent from the editor: its subject is marked.
     */
    public bool $isTest = false;

    /**
     * Whether the merge tags show made-up data (see MergeTags::sample()): a preview without a subscriber picked.
     */
    public bool $usesSampleData = false;

    /**
     * Whether the email is shown in a browser (see inBrowser()): it has no link to open it in a browser.
     */
    public bool $isWebView = false;

    /**
     * Whether the email is shown in the public archive (see forArchive()): personalised for nobody.
     */
    public bool $isArchived = false;

    /**
     * The link tags (MergeTags::LINK_TAGS) the content or the layout uses, found once.
     *
     * @var list<string>|null
     */
    private ?array $usedLinkTags = null;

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

        return self::asDocument($email, $rendered);
    }

    /**
     * A rendered email as an HTML document: a plain text one is shown preformatted.
     */
    private static function asDocument(CampaignEmail $email, string $rendered): string
    {
        if ($email->format === EmailFormat::Text) {
            return '<pre style="margin: 0; padding: 24px; white-space: pre-wrap; font: 14px/1.6 ui-monospace, Menlo, monospace; color: #18181b;">'.e($rendered).'</pre>';
        }

        return $rendered;
    }

    /**
     * The email of a recipient as the link at its top opens it in a browser: tracked like the sent one, so loading its
     * tracking image counts as an opening and its links count as clicks.
     */
    public static function inBrowser(CampaignEmail $email, CampaignRecipient $recipient): self
    {
        $mail = new self($email, $recipient);
        $mail->isWebView = true;

        return $mail;
    }

    /**
     * The email rendered as an HTML document for a browser: a plain text email is shown preformatted.
     */
    public function browserDocument(): string
    {
        return self::asDocument($this->campaignEmail, $this->render());
    }

    /**
     * The email as the public archive shows it, to anyone: a merge tag gets its fallback (or disappears), only the
     * site's own tags keep their values; it has no unsubscribe, preferences or browser link, and tracks nothing.
     */
    public static function forArchive(CampaignEmail $email): self
    {
        $mail = new self($email, null);
        $mail->isWebView = true;
        $mail->isArchived = true;

        return $mail;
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
        $mergeTags = match (true) {
            $this->isArchived => new MergeTags(MergeTags::siteValues()),
            $this->usesSampleData => MergeTags::sample(),
            default => MergeTags::forSubscriber($this->subscriber),
        };

        // Empty in the archive, so a tag shows its fallback there.
        return $mergeTags->with([
            'unsubscribe_url' => (string) $this->unsubscribeUrl(),
            'preferences_url' => (string) $this->preferencesUrl(),
            'webversion_url' => (string) $this->webViewAddress(),
        ]);
    }

    public function isPreview(): bool
    {
        return is_null($this->recipient);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: ($this->isTest ? __('campaigns.test_mail.subject_prefix').' ' : '').$this->mergeTags()->inText($this->isArchived ? $this->campaignEmail->archiveSubject() : $this->campaignEmail->subjectFor($this->recipient)),
        );
    }

    public function content(): Content
    {
        // The made-up data of a preview belongs to nobody: the preview shows every block.
        $emailContent = new EmailContent($this->campaignEmail, $this->mergeTags(), $this->usesSampleData ? null : $this->subscriber);

        $data = [
            'contentText' => $emailContent->text(),
            'unsubscribeUrl' => $this->usesLinkTag('unsubscribe_url') ? null : $this->unsubscribeUrl(),
            'preferencesUrl' => $this->usesLinkTag('preferences_url') ? null : $this->preferencesUrl(),
            'webViewUrl' => $this->webViewUrl(),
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
                htmlString: $this->trackLinks($this->withHeader($this->withFooter($emailContent->html(), $data))),
            );
        }

        if ($layout = $this->campaignEmail->layoutToSendIn()) {
            return new Content(
                text: 'mail.campaign-text',
                with: $data,
                htmlString: $this->trackLinks($this->withHeader($this->withFooter($layout->wrap($emailContent->html(), $this->mergeTags()), $data))),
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

        return fn (array $data): HtmlString => new HtmlString($this->trackLinks($this->withHeader((string) $render($data))));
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
     * Point the web links of the HTML at the click tracking route. The browser and the unsubscribe links are left as
     * they are, so neither counts as a click; a preview is left as it is too.
     */
    public function trackLinks(string $html): string
    {
        if ($this->isPreview()) {
            return $html;
        }

        $untrackedUrls = array_filter([$this->unsubscribeUrl(), $this->preferencesUrl(), $this->webViewAddress()]);

        return (string) preg_replace_callback(
            '~(<a\s[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2~is',
            function (array $match) use ($untrackedUrls): string {
                $url = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5);

                if (! preg_match('~^https?://~i', $url) || in_array($url, $untrackedUrls, true)) {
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

    /**
     * The unsubscribe link: '#' in a preview, none in the archive.
     */
    private function unsubscribeUrl(): ?string
    {
        if ($this->isArchived) {
            return null;
        }

        return $this->isPreview() ? '#' : $this->subscriber->unsubscribeUrl($this->campaignEmail);
    }

    /**
     * The link of the subscriber's preferences page: '#' in a preview, none in the archive.
     */
    private function preferencesUrl(): ?string
    {
        if ($this->isArchived) {
            return null;
        }

        return $this->isPreview() ? '#' : $this->subscriber->preferencesUrl();
    }

    /**
     * The link at the top of the email that opens it in a browser: none in the browser itself, which needs no such
     * link, nor when the content puts the link where it belongs with {{ webversion_url }}.
     */
    private function webViewUrl(): ?string
    {
        if ($this->isWebView || $this->usesLinkTag('webversion_url')) {
            return null;
        }

        return $this->webViewAddress();
    }

    /**
     * The address of the email in a browser: '#' in a preview, none in the archive.
     */
    private function webViewAddress(): ?string
    {
        if ($this->isArchived) {
            return null;
        }

        return $this->isPreview() ? '#' : URL::signedRoute('campaigns.web-view', $this->trackingParameters());
    }

    /**
     * Whether the content or the layout uses the link tag, so the automatic link of its kind is left out.
     */
    private function usesLinkTag(string $key): bool
    {
        $content = new EmailContent($this->campaignEmail);

        $this->usedLinkTags ??= array_values(array_filter(MergeTags::LINK_TAGS, fn (string $tag): bool => $content->usesTag($tag)));

        return in_array($key, $this->usedLinkTags, true);
    }

    /**
     * Put the link that opens the email in a browser at the top of the body of an HTML document.
     */
    private function withHeader(string $document): string
    {
        $webViewUrl = $this->webViewUrl();

        if (is_null($webViewUrl)) {
            return $document;
        }

        $header = view('mail.campaign-header', ['webViewUrl' => $webViewUrl])->render();

        if (! preg_match('~<body\b[^>]*>~i', $document, $match, PREG_OFFSET_CAPTURE)) {
            return $header.$document;
        }

        $bodyStart = $match[0][1] + strlen($match[0][0]);

        return substr($document, 0, $bodyStart).$header.substr($document, $bodyStart);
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
