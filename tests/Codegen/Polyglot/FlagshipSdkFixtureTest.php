<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

use PHPUnit\Framework\TestCase;

/**
 * The fixture is four files written by one run of the flagship's `sdk:capture-model`. Every other test in this
 * directory reads them, so this one checks what those tests assume: the files belong together, they came from a
 * committed tree, and the model is the wrapped one (each operation says where its parameters travel, which media
 * types it takes and answers with, and which stream its route declares).
 *
 * It does not check that the fixture is current, and it cannot check that `php-client.json` is what the PHP generator
 * emits from the other two: that generator needs classes only the host installs, so the host's capture command checks
 * it before it writes. The fixture is a frozen snapshot of the commit `provenance.json` names; the flagship's own
 * guards keep the emitted clients current.
 */
class FlagshipSdkFixtureTest extends TestCase
{
    private const LOCATIONS = ['path', 'query', 'header', 'cookie'];

    public function test_provenance_names_the_bytes_of_the_two_files_beside_it(): void
    {
        $provenance = FlagshipSdkFixture::provenance();

        $this->assertSame(hash_file('sha256', FlagshipSdkFixture::DIR.'/model.json'), $provenance['model']['sha256']);
        $this->assertSame(hash_file('sha256', FlagshipSdkFixture::DIR.'/options.json'), $provenance['options']['sha256']);
    }

    public function test_provenance_names_the_php_client_beside_it(): void
    {
        $files = FlagshipSdkFixture::phpClient();
        $provenance = FlagshipSdkFixture::provenance()['phpClient'];

        $inPathOrder = $files;
        ksort($inPathOrder);
        $this->assertSame(array_keys($inPathOrder), array_keys($files), 'the file map is in path order');

        // The rule provenance.json states in `phpClient.digestOf`.
        $digest = hash_init('sha256');
        foreach ($files as $path => $contents) {
            hash_update($digest, $path."\0".hash('sha256', $contents)."\n");
        }

        $this->assertSame(count($files), $provenance['files']);
        $this->assertSame(hash_final($digest), $provenance['sha256']);
    }

    public function test_the_php_client_has_one_resource_for_each_domain_the_options_register(): void
    {
        $resources = [];
        foreach (array_keys(FlagshipSdkFixture::phpClient()) as $path) {
            if (preg_match('#^Resource/(\w+)\.php$#', $path, $match) === 1) {
                $resources[] = $match[1];
            }
        }
        $domains = array_keys(FlagshipSdkFixture::options()['domains']);
        sort($resources);
        sort($domains);

        $this->assertNotEmpty($resources);
        $this->assertSame($domains, $resources);
    }

    public function test_provenance_counts_are_the_models_and_the_options_counts(): void
    {
        $model = FlagshipSdkFixture::model();
        $provenance = FlagshipSdkFixture::provenance();

        foreach (['records', 'enums', 'aliases', 'operations'] as $part) {
            $this->assertSame(count($model[$part]), $provenance['model'][$part], $part);
        }
        $this->assertSame(count(FlagshipSdkFixture::options()['domains']), $provenance['options']['domains']);
        $this->assertSame(count(array_unique(FlagshipSdkFixture::registered())), $provenance['options']['registeredOperations']);
    }

    public function test_the_fixture_was_captured_from_a_committed_host_tree(): void
    {
        $host = FlagshipSdkFixture::provenance()['host'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $host['commit']);
        $this->assertSame([], $host['uncommitted'], 'regenerate the fixture from a clean flagship worktree');
    }

    public function test_the_options_hold_nothing_that_names_the_host(): void
    {
        $options = FlagshipSdkFixture::options();

        $this->assertArrayNotHasKey('source', $options);
        $this->assertArrayNotHasKey('out_dir', $options);
        $this->assertNotEmpty($options['domains']);
    }

    public function test_every_operation_is_keyed_once(): void
    {
        $keys = array_map(self::key(...), FlagshipSdkFixture::model()['operations']);

        $this->assertSame([], array_keys(array_filter(array_count_values($keys), fn (int $count): bool => $count > 1)));
    }

    public function test_every_registered_operation_is_in_the_model(): void
    {
        $registered = FlagshipSdkFixture::registered();
        $keys = array_map(self::key(...), FlagshipSdkFixture::model()['operations']);

        $this->assertNotEmpty($registered);
        $this->assertSame([], array_values(array_diff($registered, $keys)));
    }

    public function test_every_operation_says_where_its_parameters_travel(): void
    {
        foreach (FlagshipSdkFixture::model()['operations'] as $operation) {
            $key = self::key($operation);
            $this->assertArrayHasKey('parameterLocations', $operation['meta'] ?? [], $key);

            $locations = $operation['meta']['parameterLocations'];
            $this->assertSame(array_column($operation['params'] ?? [], 'name'), array_column($locations, 'name'), $key);
            $this->assertSame([], array_values(array_diff(array_column($locations, 'in'), self::LOCATIONS)), $key);
        }
    }

    public function test_every_operation_lists_its_request_and_response_media_types(): void
    {
        foreach (FlagshipSdkFixture::model()['operations'] as $operation) {
            $key = self::key($operation);
            $this->assertIsList($operation['meta']['requestContent'] ?? null, $key);
            $this->assertIsArray($operation['meta']['responseContent'] ?? null, $key);

            foreach ($operation['meta']['responseContent'] as $status => $mediaTypes) {
                $this->assertMatchesRegularExpression('/^([1-5][0-9X]{2}|default)$/', (string) $status, $key);
                $this->assertIsList($mediaTypes, $key);
            }
        }
    }

    public function test_every_operation_says_which_stream_its_route_declares(): void
    {
        foreach (FlagshipSdkFixture::model()['operations'] as $operation) {
            $key = self::key($operation);
            $this->assertArrayHasKey('streamEvents', $operation['meta'] ?? [], $key);

            // Null would say the host had no route to read. Every operation of a captured model has one.
            $this->assertIsList($operation['meta']['streamEvents'], $key);
            foreach ($operation['meta']['streamEvents'] as $event) {
                $this->assertIsString($event, $key);
                $this->assertNotSame('', $event, $key);
            }
        }
    }

    /**
     * The host reads the stream from its router and the media types from the spec. An all-empty `streamEvents` would
     * look the same whether no route streams or the reader read nothing, so the two readings are held to each other
     * where they overlap.
     */
    public function test_every_operation_the_spec_shows_as_an_event_stream_has_a_route_that_declares_one(): void
    {
        $shown = [];
        $undeclared = [];
        foreach (FlagshipSdkFixture::model()['operations'] as $operation) {
            if (! in_array('text/event-stream', array_merge(...array_values($operation['meta']['responseContent'] ?: [[]])), true)) {
                continue;
            }
            $shown[] = self::key($operation);
            if ($operation['meta']['streamEvents'] === []) {
                $undeclared[] = self::key($operation);
            }
        }

        $this->assertNotEmpty($shown, 'the fixture holds no event-stream operation, so this check compares nothing');
        $this->assertSame([], $undeclared);
    }

    /**
     * @param  array<string, mixed>  $operation
     */
    private static function key(array $operation): string
    {
        return "{$operation['method']} {$operation['path']}";
    }
}
