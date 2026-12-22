<?php

namespace App\Models;

use App\Enums\CustomFieldType;
use Database\Factories\CustomFieldFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The definition of a custom subscriber field: the key it is stored under in the subscribers' "attributes" (also its
 * merge tag, e.g. {{ city }}), a label and a type. Deleting a definition does not touch the subscribers' data.
 *
 * @property int $id
 * @property string $uuid
 * @property string $key
 * @property string $label
 * @property CustomFieldType $type
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['key', 'label', 'type'])]
class CustomField extends Model
{
    /** @use HasFactory<CustomFieldFactory> */
    use HasFactory, HasUuids;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'text',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CustomFieldType::class,
        ];
    }

    /**
     * How many subscribers have a value in the field.
     */
    public function subscribersFilledCount(): int
    {
        $column = 'attributes->'.$this->key;

        return Subscriber::query()->whereNotNull($column)->where($column, '!=', '')->count();
    }

    /**
     * The uuid is a public identifier; the primary key stays an auto-incrementing id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }
}
