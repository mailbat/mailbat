<?php

namespace App\Mail;

use App\Enums\EmailFormat;
use App\Models\CampaignEmail;
use App\Models\EmailTemplate;
use App\Models\Subscriber;
use App\Models\TransactionalMessage;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * A transactional email asked for through the API (see TransactionalMessage): a template of the library rendered like
 * a campaign email, in its layout and with the sender's company details in the footer, its merge tags filled in with
 * the data of the call (which win) and, when the address belongs to a subscriber, their data. It has no unsubscribe
 * link, browser link or tracking: a password reminder or a receipt is not a newsletter.
 */
class TransactionalMail extends Mailable
{
    /**
     * The template as an email that is not saved, so it is rendered the way a campaign email is.
     */
    private CampaignEmail $email;

    /**
     * The data and the attachments of the call, taken when the email is made: the message forgets them once sent.
     *
     * @var array<string, string>
     */
    private array $data;

    /**
     * @var list<array{filename: string, path: string, content_type: string|null}>
     */
    private array $attachmentFiles;

    public function __construct(public TransactionalMessage $message, EmailTemplate $template)
    {
        $this->data = $message->data ?? [];
        $this->attachmentFiles = $message->attachments ?? [];

        $this->email = new CampaignEmail([
            'subject' => (string) $template->subject,
            'format' => $template->format,
            'body' => $template->body,
            'blocks' => $template->blocks,
            'email_layout_id' => $template->email_layout_id,
        ]);
    }

    /**
     * The values of the merge tags: the subscriber's (or just the address), the site's, then the data of the call. The
     * link tags of the campaigns stay empty, so they show their fallback.
     */
    public function mergeTags(): MergeTags
    {
        $subscriber = $this->message->subscriber ?? new Subscriber(['email' => $this->message->to]);

        return MergeTags::forSubscriber($subscriber)
            ->with(array_fill_keys(MergeTags::LINK_TAGS, ''))
            ->with($this->data);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mergeTags()->inText(filled($this->message->subject) ? (string) $this->message->subject : $this->email->subject));
    }

    public function content(): Content
    {
        $mergeTags = $this->mergeTags();
        $emailContent = new EmailContent($this->email, $mergeTags, $this->message->subscriber ?? new Subscriber(['email' => $this->message->to]));

        $data = [
            'contentText' => $emailContent->text(),
            'unsubscribeUrl' => null,
            'preferencesUrl' => null,
            'webViewUrl' => null,
            'senderDetails' => SenderDetails::lines(),
            'openTrackingUrl' => null,
        ];

        if ($this->email->format === EmailFormat::Text) {
            return new Content(text: 'mail.campaign-text', with: $data);
        }

        if ($emailContent->isHtmlDocument()) {
            return new Content(text: 'mail.campaign-text', with: $data, htmlString: $this->withFooter($emailContent->html(), $data));
        }

        if ($layout = $this->email->layoutToSendIn()) {
            return new Content(text: 'mail.campaign-text', with: $data, htmlString: $this->withFooter($layout->wrap($emailContent->html(), $mergeTags), $data));
        }

        // HTML in the Markdown template has to stay one HTML block for the Markdown parser.
        $html = preg_replace('/\R[ \t]*(?=\R)/', '', trim($emailContent->html())) ?? $emailContent->html();

        return new Content(markdown: 'mail.campaign', text: 'mail.campaign-text', with: [...$data, 'contentHtml' => new HtmlString("<div>\n".$html."\n</div>")]);
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return array_map(function (array $attachment): Attachment {
            $file = Attachment::fromStorageDisk(TransactionalMessage::ATTACHMENT_DISK, $attachment['path'])->as($attachment['filename']);

            return filled($attachment['content_type']) ? $file->withMime((string) $attachment['content_type']) : $file;
        }, $this->attachmentFiles);
    }

    /**
     * Put the footer (the sender's company details) at the end of a whole HTML document.
     *
     * @param  array<string, mixed>  $data
     */
    private function withFooter(string $document, array $data): string
    {
        if ($data['senderDetails'] === []) {
            return $document;
        }

        $footer = view('mail.campaign-footer', $data)->render();
        $bodyEnd = strripos($document, '</body>');

        return $bodyEnd === false ? $document.$footer : substr($document, 0, $bodyEnd).$footer.substr($document, $bodyEnd);
    }
}
