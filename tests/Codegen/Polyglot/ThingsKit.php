<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use InvalidArgumentException;
use Splicewire\Beam\Tests\Codegen\Polyglot\PolyglotModel as M;

/**
 * A small model and the options for it, which between them use every hint the resolver reads. The comparison and the
 * reader are tested on the PHP client the real generator writes for it.
 */
final class ThingsKit
{
    /**
     * Ten registered operations over two services, and one the registry leaves out. Between them: a renamed path
     * argument, a second name for a typed method, a declared default, a parameter left out because its name is
     * taken, a query family, a body member that repeats the path argument, a body taken as one payload argument, a
     * collapsed body, a renamed method parameter, a fixed argument with a variant fixing it otherwise, two
     * projections, a declared refusal, and a multipart body with a list part and a boolean part.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function kit(): array
    {
        $model = M::make()
            ->record('Thing', ['id' => M::string(), 'name' => M::string()])
            ->record('ThingError', ['code' => M::string(), 'detail' => M::string()])
            ->operation(
                'GET /things',
                [
                    M::query('q'), M::query('page', M::optional(M::int())), M::query('perPage', M::optional(M::int())), M::query('per_page', M::optional(M::int())),
                    M::query('filter[name]'), M::query('filter[kind]'), M::query('archived', M::optional(M::bool())),
                ],
                returns: M::ref('Thing'),
                many: true,
                meta: ['parameterDefaults' => ['page' => 1]],
            )
            ->operation('GET /things/{id}', [M::path('id')], returns: M::ref('Thing'))
            ->operation(
                'POST /things',
                body: ['name' => M::string(), 'note' => M::optional(M::string()), 'tags' => M::listOf(M::string()), 'weight' => M::optional(M::int())],
                returns: M::ref('Thing'),
                meta: ['errors' => ['422' => ['ref' => 'ThingError', 'required' => ['code', 'detail']]]],
            )
            ->operation('POST /things/{id}', [M::path('id')], ['id' => M::string(), 'name' => M::optional(M::string())], returns: M::ref('Thing'))
            ->operation('PUT /things/{id}/note', [M::path('id')], ['name' => M::string(), 'note' => M::optional(M::string())], returns: M::ref('Thing'))
            ->operation('POST /things/{id}/publish', [M::path('id'), M::query('async', M::optional(M::bool()))], ['mode' => M::optional(M::string())], returns: M::ref('Thing'))
            ->operation('POST /things/{id}/import', [M::path('id')], ['source' => M::string(), 'rows' => M::listOf(M::json())])
            ->operation('GET /things/{id}/export', [M::path('id'), M::query('format')], meta: ['parameterDefaults' => ['format' => 'html']])
            ->operation('GET /things/{id}/history', [M::path('id')])
            ->operation(
                'POST /uploads',
                body: ['file' => M::string(), 'title' => M::optional(M::string()), 'tags' => M::listOf(M::string()), 'public' => M::bool()],
                meta: ['multipart' => true, 'multipartFile' => 'file'],
            )
            ->operation('DELETE /things/{id}', [M::path('id')])
            ->toArray();

        $options = [
            'domains' => [
                'Things' => [
                    'GET /things', 'GET /things/{id}', 'POST /things', 'POST /things/{id}', 'PUT /things/{id}/note', 'POST /things/{id}/publish',
                    'POST /things/{id}/import', 'GET /things/{id}/export', 'DELETE /things/{id}',
                ],
                'Uploads' => ['POST /uploads'],
            ],
            'data' => ['Thing' => 'Acme\\Wire\\Thing', 'ThingError' => 'Acme\\Wire\\ThingError'],
            'requests' => [
                'GET /things' => ['resource' => ['raw' => 'listResponse', 'typed' => 'list']],
                'GET /things/{id}' => ['pathParams' => ['id' => 'thingId'], 'resource' => ['raw' => 'getThing', 'typed' => 'get', 'typedAliases' => ['find']]],
                'POST /things' => ['resource' => ['raw' => 'createResponse', 'typed' => 'create']],
                'PUT /things/{id}/note' => ['resource' => ['raw' => 'replaceResponse', 'typed' => 'replace', 'body' => 'payload']],
                'POST /things/{id}/publish' => ['resource' => [
                    'parameters' => ['id' => 'thing'], 'raw' => 'publishThing', 'typed' => 'publish', 'bind' => ['async' => true],
                    'variants' => [['parameters' => ['id' => 'thing'], 'raw' => 'publishNowResponse', 'typed' => 'publishNow', 'bind' => ['async' => false]]],
                ]],
                'POST /things/{id}/import' => ['collapseBody' => 'payload', 'resource' => ['raw' => 'importThing', 'typed' => 'import', 'result' => ['type' => 'array', 'path' => 'data', 'required' => ['id']]]],
                'GET /things/{id}/export' => ['resource' => ['raw' => 'exportThing', 'typed' => 'exportUrl', 'result' => ['type' => 'string', 'path' => 'data.url']]],
            ],
        ];

        return [$model, $options];
    }

    /**
     * @param  array<string, mixed>  $model
     */
    public static function at(array $model, string $key): int
    {
        foreach ($model['operations'] as $at => $operation) {
            if ("{$operation['method']} {$operation['path']}" === $key) {
                return $at;
            }
        }

        throw new InvalidArgumentException("The kit has no operation [{$key}].");
    }
}
