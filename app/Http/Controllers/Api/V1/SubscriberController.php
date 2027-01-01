<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ConsentSource;
use App\Enums\SubscriberStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\SubscriberResource;
use App\Models\ApiToken;
use App\Models\CustomField;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use App\Rules\NotBlocked;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SubscriberController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'email' => ['sometimes', 'string', 'max:255'],
            'search' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', Rule::enum(SubscriberStatus::class)],
            'list' => ['sometimes', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $subscribers = Subscriber::query()
            ->with('mailingLists')
            ->when(isset($filters['email']), fn ($query) => $query->where('email', mb_strtolower(trim($filters['email']))))
            ->when(isset($filters['search']), fn ($query) => $query->search($filters['search']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['list']), fn ($query) => $query->whereHas('mailingLists', fn ($lists) => $lists->where('mailing_lists.uuid', $filters['list'])))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 50);

        return SubscriberResource::collection($subscribers);
    }

    public function show(Subscriber $subscriber): SubscriberResource
    {
        return SubscriberResource::make($subscriber->load('mailingLists'));
    }

    /**
     * Put a person on mailing lists, creating them when they are new: 201 for a new subscriber, 200 for one that is
     * already known (the call can be repeated safely). A known subscriber's name and data are only filled in where they
     * were empty, and an unsubscribed or bounced address keeps its status: only the person decides to subscribe again.
     */
    public function store(Request $request): JsonResponse
    {
        // Stored in lower case, as by the forms and the import, so the same address in other letters is the same person.
        $request->merge(['email' => is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : $request->input('email')]);

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255', new NotBlocked],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            ...$this->attributeRules(),
            'lists' => ['sometimes', 'array', 'max:50'],
            'lists.*' => ['required', 'uuid', Rule::exists('mailing_lists', 'uuid')->where('is_archived', false)],
        ]);

        $this->validateDefinedFields($data['attributes'] ?? []);

        $lists = MailingList::query()->whereIn('uuid', $data['lists'] ?? [])->get();
        $token = $this->token($request);

        $subscriber = DB::transaction(function () use ($data, $lists, $token, $request): Subscriber {
            $subscriber = Subscriber::query()->where('email', $data['email'])->lockForUpdate()->first();
            $subscriber ??= new Subscriber([
                'email' => $data['email'],
                'status' => $lists->contains('requires_double_opt_in', true) ? SubscriberStatus::Unconfirmed : SubscriberStatus::Subscribed,
            ]);

            $subscriber->first_name ??= $data['first_name'] ?? null;
            $subscriber->last_name ??= $data['last_name'] ?? null;
            $subscriber->setAttribute('attributes', [...($data['attributes'] ?? []), ...($subscriber->getAttribute('attributes') ?? [])] ?: null);
            $subscriber->save();

            $this->attachTo($subscriber, $lists, $token, $request);

            return $subscriber;
        });

        return SubscriberResource::make($subscriber->load('mailingLists'))
            ->response()
            ->setStatusCode($subscriber->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Change a subscriber's name or data (the given data keys are merged into the existing ones; a null value removes
     * a key). The status can only be changed to unsubscribed here.
     */
    public function update(Request $request, Subscriber $subscriber): SubscriberResource
    {
        $data = $request->validate([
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

        return SubscriberResource::make($subscriber->load('mailingLists'));
    }

    public function destroy(Subscriber $subscriber): Response
    {
        $subscriber->delete();

        return response()->noContent();
    }

    public function addToList(Request $request, Subscriber $subscriber, MailingList $mailingList): SubscriberResource
    {
        if ($mailingList->is_archived) {
            throw ValidationException::withMessages(['list' => __('api_tokens.errors.list_archived')]);
        }

        $this->attachTo($subscriber, collect([$mailingList]), $this->token($request), $request);

        return SubscriberResource::make($subscriber->load('mailingLists'));
    }

    public function removeFromList(Subscriber $subscriber, MailingList $mailingList): Response
    {
        $subscriber->mailingLists()->detach($mailingList);

        return response()->noContent();
    }

    /**
     * @param  iterable<MailingList>  $lists
     */
    private function attachTo(Subscriber $subscriber, iterable $lists, ApiToken $token, Request $request): void
    {
        foreach ($lists as $list) {
            $membership = MailingListSubscription::query()->where('mailing_list_id', $list->getKey())->where('subscriber_id', $subscriber->getKey())->first();

            if (is_null($membership)) {
                $subscriber->mailingLists()->attach($list, ConsentSource::Api->membership($token->name, $request->ip()));

                continue;
            }

            // Already on the list, but still waiting to confirm it: the confirmation email goes out again (rate limited).
            $membership->setRelation('subscriber', $subscriber)->setRelation('mailingList', $list);

            if ($membership->awaitsConfirmation()) {
                $membership->resendConfirmationMail();
            }
        }
    }

    private function token(Request $request): ApiToken
    {
        /** @var ApiToken */
        return $request->attributes->get('api_token');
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
