<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Conformance;

use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Splicewire\Beam\Codegen\Polyglot\Conformance\WireRecorder;
use Splicewire\Beam\Tests\Codegen\Polyglot\Conformance\Fake\FakeClient;

/**
 * How the recorder turns a corpus case into a call of the PHP client, and a request the client sent into what the
 * corpus holds. The client here is {@see FakeClient}: the real one needs Saloon, which this package does not install,
 * and is recorded by `composer polyglot:wire-corpus`.
 */
final class WireRecorderTest extends TestCase
{
    public function test_each_parameter_takes_the_argument_of_its_name(): void
    {
        $this->assertSame(['thingId' => 'thing-1'], $this->called('get', ['thingId' => 'thing-1']));
    }

    public function test_a_parameter_with_a_default_keeps_it_when_the_case_names_nothing_for_it(): void
    {
        $this->assertSame(
            ['name' => 'a', 'note' => 'b', 'tags' => ['c'], 'weight' => 7],
            $this->called('create', ['name' => 'a', 'note' => 'b', 'tags' => ['c']]),
        );
    }

    public function test_a_required_parameter_that_allows_null_takes_null_when_the_case_names_nothing_for_it(): void
    {
        $this->assertSame(
            ['name' => 'a', 'note' => null, 'tags' => ['c'], 'weight' => 3],
            $this->called('create', ['name' => 'a', 'tags' => ['c'], 'weight' => 3]),
        );
    }

    public function test_a_required_parameter_that_does_not_allow_null_fails_the_case_by_name(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The case gives nothing for the required parameter count of count().');

        $this->called('count', ['id' => 'a']);
    }

    public function test_the_arguments_no_parameter_is_named_for_go_into_the_one_required_array_parameter(): void
    {
        $this->assertSame(
            ['id' => 'a', 'payload' => ['name' => 'b', 'note' => 'c']],
            $this->called('replace', ['id' => 'a', 'name' => 'b', 'note' => 'c']),
        );
    }

    public function test_arguments_no_parameter_is_named_for_fail_the_case_without_one_array_parameter_to_take_them(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The method get() has no parameter for the argument(s) name, note.');

        $this->called('get', ['thingId' => 'a', 'name' => 'b', 'note' => 'c']);
    }

    public function test_two_required_array_parameters_are_not_a_payload(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The method merge() has no parameter for the argument(s) name.');

        $this->called('merge', ['name' => 'b']);
    }

    public function test_the_file_argument_is_its_content_and_its_file_name(): void
    {
        $this->assertSame(
            ['file' => 'the bytes', 'fileName' => 'a.txt', 'title' => null],
            $this->called('upload', ['file' => ['filename' => 'a.txt', 'content' => 'the bytes']], 'file'),
        );
    }

    public function test_a_file_argument_that_is_not_a_name_and_its_content_fails_the_case(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The file argument file is not a file name and its content.');

        $this->called('upload', ['file' => 'the bytes'], 'file');
    }

    public function test_a_method_that_throws_after_sending_has_still_sent_its_request(): void
    {
        $this->assertSame('POST', $this->recorder()->record($this->job('refusedAfterSending'))['method']);
    }

    public function test_a_method_that_throws_before_sending_fails_the_case_with_what_it_threw(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The PHP client sent nothing: RuntimeException: no route');

        $this->recorder()->record($this->job('refusedBeforeSending'));
    }

    public function test_a_method_that_sends_nothing_fails_the_case(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The PHP client sent 0 requests where one call sends one.');

        $this->recorder()->record($this->job('nothing'));
    }

    public function test_a_method_that_sends_twice_fails_the_case(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The PHP client sent 2 requests where one call sends one.');

        $this->recorder()->record($this->job('twice'));
    }

    public function test_a_method_the_service_does_not_have_fails_the_case(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The PHP client's Things has no method missing.");

        $this->recorder()->record($this->job('missing'));
    }

    public function test_a_domain_the_client_has_no_service_for_fails_the_case(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The PHP client has 0 methods returning the Widgets service where it has one.');

        $this->recorder()->record(['domain' => 'Widgets'] + $this->job('get'));
    }

    public function test_the_client_is_built_for_the_case_s_auth(): void
    {
        $seen = [];

        $recorder = new WireRecorder(function (string $auth, Closure $record) use (&$seen): object {
            $seen[] = $auth;

            return new FakeClient($record);
        });

        $recorder->record(['auth' => 'guest'] + $this->job('get', ['thingId' => 'a']));
        $recorder->record(['auth' => 'none'] + $this->job('get', ['thingId' => 'a']));

        $this->assertSame(['guest', 'none'], $seen);
    }

    public function test_a_request_is_held_as_its_method_path_decoded_query_four_headers_and_body(): void
    {
        $request = WireRecorder::reduce(
            'post',
            '/things/a%20b',
            'tags%5B0%5D=x&tags%5B1%5D=y+z&archived=1&bare',
            [
                'user-agent' => 'client',
                'x-guest-token' => 'guest',
                'content-type' => 'Application/JSON; charset=utf-8',
                'authorization' => 'Bearer token',
                'accept' => 'application/json',
            ],
            '{"name":"a","weight":1.0,"filter":{},"tags":[]}',
        );

        $this->assertSame(
            '{"method":"POST","path":"/things/a%20b","query":[["tags[0]","x"],["tags[1]","y z"],["archived","1"],["bare",""]],'
            .'"headers":{"accept":"application/json","authorization":"Bearer token","content-type":"application/json","x-guest-token":"guest"},'
            .'"body":{"kind":"json","json":{"name":"a","weight":1.0,"filter":{},"tags":[]}}}',
            json_encode($request, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
        );
    }

    public function test_a_request_with_no_body_and_no_headers_is_held_as_none(): void
    {
        $this->assertSame(
            '{"method":"GET","path":"/things","query":[],"headers":{},"body":{"kind":"none"}}',
            json_encode(WireRecorder::reduce('GET', '/things', '', [], ''), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    public function test_a_multipart_body_is_held_as_its_parts_in_order(): void
    {
        $body = "--edge\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\nContent-Length: 9\r\n\r\nthe\r\nbytes\r\n"
            ."--edge\r\nContent-Disposition: form-data; name=\"tags\"\r\n\r\nx\r\n"
            ."--edge\r\nContent-Disposition: form-data; name=\"tags\"\r\n\r\n\r\n"
            ."--edge--\r\n";

        $request = WireRecorder::reduce('POST', '/uploads', '', ['content-type' => 'multipart/form-data; boundary="edge"'], $body);

        $this->assertSame(['content-type' => 'multipart/form-data'], (array) $request['headers']);
        $this->assertSame([
            'kind' => 'multipart',
            'parts' => [
                ['name' => 'file', 'filename' => 'a.txt', 'content' => "the\r\nbytes"],
                ['name' => 'tags', 'content' => 'x'],
                ['name' => 'tags', 'content' => ''],
            ],
        ], $request['body']);
    }

    public function test_a_multipart_body_whose_header_names_no_boundary_fails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('names no boundary');

        WireRecorder::reduce('POST', '/uploads', '', ['content-type' => 'multipart/form-data'], '');
    }

    /**
     * What the method was called with: every fake method sends its arguments as its body.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function called(string $method, array $arguments, ?string $file = null): array
    {
        $request = $this->recorder()->record($this->job($method, $arguments, $file));

        /** @var array<string, mixed> */
        return json_decode((string) json_encode($request['body']['json'], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    private function recorder(): WireRecorder
    {
        return new WireRecorder(static fn (string $auth, Closure $record): object => new FakeClient($record));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{id: string, domain: string, method: string, auth: string, arguments: array<string, mixed>, file: string|null}
     */
    private function job(string $method, array $arguments = [], ?string $file = null): array
    {
        return ['id' => "Things.{$method}.minimal", 'domain' => 'Things', 'method' => $method, 'auth' => 'bearer', 'arguments' => $arguments, 'file' => $file];
    }
}
