<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Conformance\Fake\Resource;

use Closure;
use RuntimeException;

/**
 * A service with one method for each way the recorder turns a case into a call. Each sends its arguments as a JSON
 * body, so a test reads back exactly what the method was called with.
 */
final class Things
{
    /**
     * @param  Closure(string, string, string, array<string, string>, string): void  $record
     */
    public function __construct(private readonly Closure $record) {}

    public function get(string $thingId): void
    {
        $this->send(['thingId' => $thingId]);
    }

    /** `note` has no default and allows `null`, as an optional parameter declared ahead of a required one does. */
    public function create(string $name, ?string $note, array $tags, ?int $weight = 7): void
    {
        $this->send(['name' => $name, 'note' => $note, 'tags' => $tags, 'weight' => $weight]);
    }

    public function replace(string $id, array $payload): void
    {
        $this->send(['id' => $id, 'payload' => $payload]);
    }

    public function upload(mixed $file, string $fileName, ?string $title = null): void
    {
        $this->send(['file' => $file, 'fileName' => $fileName, 'title' => $title]);
    }

    public function count(string $id, int $count): void
    {
        $this->send(['id' => $id, 'count' => $count]);
    }

    public function merge(array $left, array $right): void
    {
        $this->send(['left' => $left, 'right' => $right]);
    }

    public function nothing(): void {}

    public function twice(): void
    {
        $this->send([]);
        $this->send([]);
    }

    public function refusedAfterSending(): void
    {
        $this->send([]);

        throw new RuntimeException('The response is missing a required value.');
    }

    public function refusedBeforeSending(): void
    {
        throw new RuntimeException('no route');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function send(array $body): void
    {
        ($this->record)('post', '/things', '', ['accept' => 'application/json', 'content-type' => 'application/json'], json_encode((object) $body, JSON_THROW_ON_ERROR));
    }
}
