<?php

namespace App\Models;

use App\Enums\SubscriberStatus;
use Database\Factories\SubscriberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A recipient of the mail lists.
 *
 * "attributes" holds any custom data about the subscriber as JSON (e.g. company, city). Its name matches Eloquent's
 * internal $attributes property: read and write it as $subscriber->attributes from outside the model, and through
 * getAttribute('attributes') / setAttribute('attributes', ...) inside it.
 *
 * @property int $id
 * @property string $uuid
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string $email
 * @property SubscriberStatus $status
 * @property array<string, mixed>|null $attributes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['first_name', 'last_name', 'email', 'status', 'attributes'])]
class Subscriber extends Model
{
    /** @use HasFactory<SubscriberFactory> */
    use HasFactory, HasUuids;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'subscribed',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriberStatus::class,
            'attributes' => 'array',
        ];
    }

    /**
     * The name in Hungarian order ("last first"), or null when neither part is known.
     */
    public function fullName(): ?string
    {
        $fullName = trim("{$this->last_name} {$this->first_name}");

        return $fullName === '' ? null : $fullName;
    }

    /**
     * The uuid is a public identifier (e.g. for unsubscribe links); the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }
}
