<?php

namespace App\Models;

use App\Enums\EmailFormat;
use Database\Factories\ReusableBlockFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One or more blocks of the drag and drop editor kept under a name (e.g. a header, a signature, a product box), to put
 * into any email. The email gets a copy: changing the reusable block later does not change the emails it was put in.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $user_id Who made it.
 * @property string $name
 * @property list<array<string, mixed>> $blocks
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'name', 'blocks'])]
class ReusableBlock extends Model
{
    /** @use HasFactory<ReusableBlockFactory> */
    use HasFactory, HasUuids;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'blocks' => '[]',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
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
     * Reusable blocks whose name contains the search term.
     *
     * @param  Builder<ReusableBlock>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        $term = trim($term);

        if ($term !== '') {
            $query->where('name', 'like', '%'.$term.'%');
        }
    }

    /**
     * Copies of the blocks, each with a new id of its own, to put into an email next to its other blocks.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function withNewIds(array $blocks): array
    {
        return array_map(fn (array $block): array => [...$block, 'id' => self::newBlockId()], $blocks);
    }

    /**
     * A new id for a block of the drag and drop editor.
     */
    public static function newBlockId(): string
    {
        return 'b'.Str::lower(Str::random(10));
    }

    /**
     * An unsaved campaign email with only these blocks, to render (e.g. for a preview).
     */
    public function toEmail(): CampaignEmail
    {
        return new CampaignEmail(['subject' => $this->name, 'format' => EmailFormat::Blocks, 'blocks' => $this->blocks]);
    }
}
