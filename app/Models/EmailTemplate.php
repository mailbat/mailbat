<?php

namespace App\Models;

use App\Enums\EmailFormat;
use Database\Factories\EmailTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A whole email kept in the template library: its content (in any format), its layout and, optionally, its subject. A
 * new campaign email can start from it, and an email can be saved as one. The email gets a copy: changing the template
 * later does not change the emails made from it.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $user_id Who made it.
 * @property int|null $email_layout_id
 * @property string $name
 * @property string|null $description
 * @property string|null $subject
 * @property EmailFormat $format
 * @property string $body The written content (Markdown, HTML or plain text, see the format).
 * @property list<array<string, mixed>>|null $blocks The content put together in the drag and drop editor.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read EmailLayout|null $layout
 */
#[Fillable(['user_id', 'email_layout_id', 'name', 'description', 'subject', 'format', 'body', 'blocks'])]
class EmailTemplate extends Model
{
    /** @use HasFactory<EmailTemplateFactory> */
    use HasFactory, HasUuids;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'body' => '',
        'format' => 'blocks',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => EmailFormat::class,
            'blocks' => 'array',
        ];
    }

    /**
     * The uuid is the public identifier in the URLs; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<EmailLayout, $this>
     */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(EmailLayout::class, 'email_layout_id');
    }

    /**
     * Templates whose name or description contains the search term.
     *
     * @param  Builder<EmailTemplate>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        $term = trim($term);

        if ($term === '') {
            return;
        }

        $query->where(fn (Builder $query) => $query
            ->where('name', 'like', '%'.$term.'%')
            ->orWhere('description', 'like', '%'.$term.'%'));
    }

    /**
     * A template made from a campaign email: the same content, layout and subject.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function makeFromEmail(CampaignEmail $email, array $attributes = []): self
    {
        return new self([
            'subject' => $email->subject,
            'format' => $email->format,
            'body' => $email->body,
            'blocks' => $email->blocks,
            'email_layout_id' => $email->email_layout_id,
            ...$attributes,
        ]);
    }

    /**
     * The attributes a campaign email gets from the template: its content and layout (the subject only when it has
     * one). The blocks get new ids, so they never clash with the email's other blocks.
     *
     * @return array<string, mixed>
     */
    public function contentForEmail(): array
    {
        return [
            ...(blank($this->subject) ? [] : ['subject' => $this->subject]),
            'format' => $this->format,
            'body' => $this->body,
            'blocks' => is_null($this->blocks) ? null : ReusableBlock::withNewIds($this->blocks),
            'email_layout_id' => $this->email_layout_id,
        ];
    }

    /**
     * An unsaved campaign email with the template's content, to render (e.g. for a preview).
     */
    public function toEmail(): CampaignEmail
    {
        $email = new CampaignEmail([
            'subject' => $this->subject ?? $this->name,
            'format' => $this->format,
            'body' => $this->body,
            'blocks' => $this->blocks,
            'email_layout_id' => $this->email_layout_id,
        ]);
        $email->setRelation('layout', $this->layout);

        return $email;
    }

    public function hasContent(): bool
    {
        return $this->toEmail()->hasContent();
    }

    /**
     * A copy of the template, its name marked as a copy.
     */
    public function duplicate(): self
    {
        $copy = $this->replicate(['uuid']);
        $copy->name = Str::limit(__('content.templates.copy_name', ['name' => $this->name]), 255, '');
        $copy->save();

        return $copy;
    }
}
