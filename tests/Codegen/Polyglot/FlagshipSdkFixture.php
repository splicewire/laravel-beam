<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot;

/**
 * What the Go and Rust client emitters are tested against: the SDK model of `splicewire/splicewire-app`, the options
 * of its PHP client stack, and the PHP client those two yield. `Fixtures/flagship-sdk/README.md` says where they come
 * from and how they are regenerated; {@see FlagshipSdkFixtureTest} checks that the four files belong together.
 */
final class FlagshipSdkFixture
{
    public const DIR = __DIR__.'/Fixtures/flagship-sdk';

    /** @var array<string, array<string, mixed>> */
    private static array $read = [];

    /**
     * The model as every generator receives it (`CodegenModel::toArray()`).
     *
     * @return array{records: list<array<string, mixed>>, enums: list<array<string, mixed>>, aliases: list<array<string, mixed>>, operations: list<array<string, mixed>>}
     */
    public static function model(): array
    {
        return self::read('model.json');
    }

    /**
     * The PHP client stack's options without the two keys that name the host (`source`, `out_dir`).
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return self::read('options.json');
    }

    /**
     * The PHP client the host generated from the model and the options: file path to file contents, in path order.
     *
     * @return array<string, string>
     */
    public static function phpClient(): array
    {
        return self::read('php-client.json');
    }

    /**
     * The host commit, the installed package commits, and the digests and counts of the other three files.
     *
     * @return array<string, mixed>
     */
    public static function provenance(): array
    {
        return self::read('provenance.json');
    }

    /**
     * The `"VERB /path"` keys the options register, in registry order: domain by domain, each domain's own order.
     *
     * @return list<string>
     */
    public static function registered(): array
    {
        return array_merge(...array_values(array_map('array_values', self::options()['domains'])));
    }

    /**
     * @return array<string, mixed>
     */
    private static function read(string $file): array
    {
        return self::$read[$file] ??= json_decode((string) file_get_contents(self::DIR.'/'.$file), true, 512, JSON_THROW_ON_ERROR);
    }
}
