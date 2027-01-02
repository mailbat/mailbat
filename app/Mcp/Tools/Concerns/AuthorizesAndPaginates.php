<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\Permission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Mcp\Request;

/**
 * What the tools of the MCP server share: a tool is only offered to the user whose role has its permission (the
 * server leaves the others out of the list, and refuses to call them), and lists come in pages with the resources of
 * the REST API, so the AI apps see the same fields as the integrations.
 */
trait AuthorizesAndPaginates
{
    /**
     * The permission the user needs for the tool.
     */
    abstract protected function permission(): Permission;

    public function shouldRegister(Request $request): bool
    {
        return $request->user()?->can($this->permission()->value) ?? false;
    }

    /**
     * One page of results with the numbers the AI app needs to ask for the next one.
     *
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @param  class-string<JsonResource>  $resource
     * @return array{data: array<int, mixed>, meta: array{page: int, last_page: int, per_page: int, total: int}}
     */
    protected function page(LengthAwarePaginator $paginator, string $resource): array
    {
        return [
            'data' => $resource::collection(collect($paginator->items()))->resolve(),
            'meta' => [
                'page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
