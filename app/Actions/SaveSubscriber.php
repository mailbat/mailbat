<?php

namespace App\Actions;

use App\Enums\SubscriberStatus;
use App\Models\CustomField;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use App\Rules\NotBlocked;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creates and changes subscribers for the REST API and the MCP server, with the same validation for both: the input is
 * validated here, and a ValidationException says what is wrong with it. The consent of a new membership is recorded
 * with the values the caller gives (see ConsentSource::membership()).
 */
class SaveSubscriber
{
    /**
     * Create the subscriber, or fill in the missing details of the one with the same email address, and put them on
     * the lists. A subscriber who is new and goes onto a double opt-in list has to confirm it first.
     *
     * @param  array<string, mixed>  $input  email, first_name, last_name, attributes, lists (uuids)
     * @param  array{source: string, source_name: string|null, ip_address: string|null}  $membership
     *
     * @throws ValidationException
     */
    public function create(array $input, array $membership): Subscriber
    {
        // Stored in lower case, as by the forms and the import, so the same address in other letters is the same person.
        $input['email'] = is_string($input['email'] ?? null) ? mb_strtolower(trim($input['email'])) : ($input['email'] ?? null);

        $data = Validator::validate($input, [
            'email' => ['required', 'string', 'email:rfc', 'max:255', new NotBlocked],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            ...$this->attributeRules(),
            'lists' => ['sometimes', 'array', 'max:50'],
            'lists.*' => ['required', 'uuid', Rule::exists('mailing_lists', 'uuid')->where('is_archived', false)],
        ]);

        $this->validateDefinedFields($data['attributes'] ?? []);

        $lists = MailingList::query()->whereIn('uuid', $data['lists'] ?? [])->get();

        return DB::transaction(function () use ($data, $lists, $membership): Subscriber {
            $subscriber = Subscriber::query()->where('email', $data['email'])->lockForUpdate()->first();
            $subscriber ??= new Subscriber([
                'email' => $data['email'],
                'status' => $lists->contains('requires_double_opt_in', true) ? SubscriberStatus::Unconfirmed : SubscriberStatus::Subscribed,
            ]);

            $subscriber->first_name ??= $data['first_name'] ?? null;
            $subscriber->last_name ??= $data['last_name'] ?? null;
            $subscriber->setAttribute('attributes', [...($data['attributes'] ?? []), ...($subscriber->getAttribute('attributes') ?? [])] ?: null);
            $subscriber->save();

            $this->subscribeTo($subscriber, $lists, $membership);

            return $subscriber;
        });
    }

    /**
     * Change the name and the custom fields of the subscriber (a null value removes a field), or unsubscribe them.
     *
     * @param  array<string, mixed>  $input  first_name, last_name, attributes, status (only "unsubscribed")
     *
     * @throws ValidationException
     */
    public function update(Subscriber $subscriber, array $input): Subscriber
    {
        $data = Validator::validate($input, [
            'first_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...$this->attributeRules(),
            'status' => ['sometimes', Rule::in([SubscriberStatus::Unsubscribed->value])],
        ]);

        $this->validateDefinedFields($data['attributes'] ?? []);

        DB::transaction(function () use ($data, $subscriber): void {
            $subscriber->fill(array_intersect_key($data, array_flip(['first_name', 'last_name'])));

            if (array_key_exists('attributes', $data)) {
                $merged = array_filter([...($subscriber->getAttribute('attributes') ?? []), ...$data['attributes']], fn ($value) => ! is_null($value));
                $subscriber->setAttribute('attributes', $merged ?: null);
            }

            $subscriber->save();

            if (($data['status'] ?? null) === SubscriberStatus::Unsubscribed->value && $subscriber->status !== SubscriberStatus::Unsubscribed) {
                $subscriber->unsubscribe();
            }
        });

        return $subscriber;
    }

    /**
     * Put the subscriber on a list that is not archived.
     *
     * @param  array{source: string, source_name: string|null, ip_address: string|null}  $membership
     *
     * @throws ValidationException
     */
    public function addToList(Subscriber $subscriber, MailingList $mailingList, array $membership): void
    {
        if ($mailingList->is_archived) {
            throw ValidationException::withMessages(['list' => __('api_tokens.errors.list_archived')]);
        }

        $this->subscribeTo($subscriber, [$mailingList], $membership);
    }

    /**
     * Put the subscriber on the lists they are not on yet. On a list they still have to confirm, the confirmation
     * email goes out again (rate limited).
     *
     * @param  iterable<MailingList>  $lists
     * @param  array{source: string, source_name: string|null, ip_address: string|null}  $membership
     */
    private function subscribeTo(Subscriber $subscriber, iterable $lists, array $membership): void
    {
        foreach ($lists as $list) {
            $existing = MailingListSubscription::query()->where('mailing_list_id', $list->getKey())->where('subscriber_id', $subscriber->getKey())->first();

            if (is_null($existing)) {
                $subscriber->mailingLists()->attach($list, $membership);

                continue;
            }

            $existing->setRelation('subscriber', $subscriber)->setRelation('mailingList', $list);

            if ($existing->awaitsConfirmation()) {
                $existing->resendConfirmationMail();
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function attributeRules(): array
    {
        return [
            'attributes' => ['sometimes', 'array', 'max:50'],
            // The same keys the segments and the merge tags can address.
            'attributes.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_scalar($value) || mb_strlen((string) $value) > 1000) {
                    $fail(__('api_tokens.errors.invalid_attribute_value'));
                }
            }],
        ];
    }

    /**
     * The values of the custom fields that are defined (see CustomField) must fit their type.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws ValidationException
     */
    private function validateDefinedFields(array $attributes): void
    {
        $errors = [];

        foreach (array_keys($attributes) as $key) {
            if (! preg_match('/^[\p{L}\p{N} _-]{1,64}$/u', (string) $key)) {
                $errors["attributes.$key"] = __('api_tokens.errors.invalid_attribute_key');
            }
        }

        foreach (CustomField::query()->whereIn('key', array_keys($attributes))->get() as $field) {
            if (is_null($attributes[$field->key])) {
                continue;
            }

            $validator = validator(['value' => $attributes[$field->key]], ['value' => $field->type->valueRules()]);

            if ($validator->fails()) {
                $errors["attributes.{$field->key}"] = $validator->errors()->first('value');
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
