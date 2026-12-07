<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Conformance\Fake;

use Closure;
use Splicewire\Beam\Tests\Codegen\Polyglot\Conformance\Fake\Resource\Things;

/**
 * A client shaped as the recorder expects one: a method that takes nothing and returns each service. It sends
 * nothing; a service hands each request to `record`, as a real client's replaced HTTP handler does.
 */
final class FakeClient
{
    /**
     * @param  Closure(string, string, string, array<string, string>, string): void  $record
     */
    public function __construct(public readonly Closure $record) {}

    public function things(): Things
    {
        return new Things($this->record);
    }

    /** Takes an argument, so it is not how a service is reached. */
    public function thingsFor(string $tenant): Things
    {
        return new Things($this->record);
    }

    public static function make(): Things
    {
        return new Things(static function (): void {});
    }
}
