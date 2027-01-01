<?php

use App\Enums\ApiAbility;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

test('the description is public and can be read from any site', function () {
    $this->getJson(route('api.v1.openapi'))
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('openapi', '3.1.0')
        ->assertJsonPath('servers.0.url', url('/api/v1'));
});

test('every route of the API is described, with the ability its token needs', function () {
    $document = $this->getJson(route('api.v1.openapi'))->json();

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/v1/') && $route->getName() !== 'api.v1.openapi');

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        // "subscribers/{subscriber:uuid}/lists/{mailingList:uuid}" is described as "/subscribers/{id}/lists/{listId}".
        $path = '/'.preg_replace(['~\{mailingList(:\w+)?\}~', '~\{(?!listId\})\w+(:\w+)?\}~'], ['{listId}', '{id}'], substr($route->uri(), strlen('api/v1/')));
        $method = strtolower(collect($route->methods())->reject(fn (string $method): bool => $method === 'HEAD')->first());

        expect($document['paths'])->toHaveKey($path);
        expect($document['paths'][$path])->toHaveKey($method);

        $ability = collect($route->gatherMiddleware())
            ->map(fn (string $middleware): ?string => str_starts_with($middleware, 'api.token:') ? substr($middleware, strlen('api.token:')) : null)
            ->filter()
            ->first();

        expect($document['paths'][$path][$method]['x-mailbat-ability'])->toBe($ability, "{$method} {$path}");
    }
});

test('every reference points to a described component', function () {
    $json = $this->getJson(route('api.v1.openapi'))->getContent();
    $document = json_decode($json, true);

    preg_match_all('~"\$ref":"#/components/(\w+)/(\w+)"~', $json, $references, PREG_SET_ORDER);

    expect($references)->not->toBeEmpty();

    foreach ($references as [, $section, $name]) {
        expect($document['components'][$section] ?? [])->toHaveKey($name);
    }
});

test('the abilities of the description are those a token can have', function () {
    $document = $this->getJson(route('api.v1.openapi'))->json();

    $abilities = collect($document['paths'])->flatten(1)->pluck('x-mailbat-ability')->filter()->unique()->sort()->values()->all();

    expect($abilities)->toBe(collect(ApiAbility::values())->sort()->values()->all());
});

test('every operation answers with http status codes, a successful one among them', function () {
    $document = $this->getJson(route('api.v1.openapi'))->json();

    foreach ($document['paths'] as $path => $operations) {
        foreach (array_diff_key($operations, ['parameters' => true]) as $method => $operation) {
            $codes = array_map('strval', array_keys($operation['responses']));

            expect($codes)->each->toMatch('/^[1-5]\d\d$/')
                ->and(collect($codes)->contains(fn (string $code): bool => str_starts_with($code, '2')))->toBeTrue("{$method} {$path}");
        }
    }
});
