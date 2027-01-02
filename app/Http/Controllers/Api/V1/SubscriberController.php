<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\SaveSubscriber;
use App\Enums\ConsentSource;
use App\Enums\SubscriberStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\SubscriberResource;
use App\Models\ApiToken;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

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
    public function store(Request $request, SaveSubscriber $saveSubscriber): JsonResponse
    {
        $subscriber = $saveSubscriber->create($request->all(), $this->membership($request));

        return SubscriberResource::make($subscriber->load('mailingLists'))
            ->response()
            ->setStatusCode($subscriber->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Change a subscriber's name or data (the given data keys are merged into the existing ones; a null value removes
     * a key). The status can only be changed to unsubscribed here.
     */
    public function update(Request $request, Subscriber $subscriber, SaveSubscriber $saveSubscriber): SubscriberResource
    {
        return SubscriberResource::make($saveSubscriber->update($subscriber, $request->all())->load('mailingLists'));
    }

    public function destroy(Subscriber $subscriber): Response
    {
        $subscriber->delete();

        return response()->noContent();
    }

    public function addToList(Request $request, Subscriber $subscriber, MailingList $mailingList, SaveSubscriber $saveSubscriber): SubscriberResource
    {
        $saveSubscriber->addToList($subscriber, $mailingList, $this->membership($request));

        return SubscriberResource::make($subscriber->load('mailingLists'));
    }

    public function removeFromList(Subscriber $subscriber, MailingList $mailingList): Response
    {
        $subscriber->mailingLists()->detach($mailingList);

        return response()->noContent();
    }

    /**
     * The record of consent of the memberships the call creates: through the API, with the name of the token.
     *
     * @return array{source: string, source_name: string|null, ip_address: string|null}
     */
    private function membership(Request $request): array
    {
        /** @var ApiToken $token */
        $token = $request->attributes->get('api_token');

        return ConsentSource::Api->membership($token->name, $request->ip());
    }
}
