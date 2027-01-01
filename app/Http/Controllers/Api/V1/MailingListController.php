<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\MailingListResource;
use App\Models\MailingList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MailingListController extends Controller
{
    /**
     * The mailing lists, so an integration can look up the id of the list to put subscribers on. Archived lists are
     * left out unless ?archived=1 is given.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $lists = MailingList::query()
            ->withCount('subscribers')
            ->when(! $request->boolean('archived'), fn ($query) => $query->where('is_archived', false))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 50);

        return MailingListResource::collection($lists);
    }
}
