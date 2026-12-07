<?php

namespace Splicewire\Beam\Codegen\Polyglot\Conformance;

use InvalidArgumentException;
use Splicewire\Beam\Codegen\Polyglot\SurfaceResolver;

/**
 * The wire corpus as files: one `<Domain>.json` per service, holding the domain's cases, the request the PHP client
 * sent for each, and the methods that have no case (contract section 9).
 *
 * The text is a function of the cases and the recorded requests alone, so recording twice gives the same bytes and a
 * committed file can be compared with a fresh one as text.
 */
final class Corpus
{
    /** The base URL every case is sent to. It has no path, so a request's path is the operation's own. */
    public const BASE_URL = 'https://corpus.example.test';

    /** The token a `bearer` case's client holds. */
    public const TOKEN = 'corpus-token';

    /** The token a `guest` case's client holds. */
    public const GUEST_TOKEN = 'corpus-guest-token';

    /** What a recorded request holds. Go and Rust compare each by the rule of the contract's table. */
    public const EXPECT = ['method', 'path', 'query', 'headers', 'body'];

    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** The name of a domain's file. */
    public static function file(string $domain): string
    {
        return "{$domain}.json";
    }

    /**
     * The text of one domain's file.
     *
     * @param  array<string, mixed>  $expects  the recorded request of each case by case id, decoded with objects
     *                                         kept as objects so `{}` stays apart from `[]`
     */
    public static function encode(CaseSet $set, array $expects): string
    {
        $cases = [];

        foreach ($set->cases as $case) {
            if (! array_key_exists($case->id(), $expects)) {
                throw new InvalidArgumentException("The case {$case->id()} has no recorded request.");
            }

            $cases[] = $case->toArray() + ['expect' => $expects[$case->id()]];
        }

        $file = [
            'contract' => SurfaceResolver::CONTRACT,
            'domain' => $set->domain,
            'cases' => $cases,
            'uncased' => array_map(fn (Uncased $uncased): array => $uncased->toArray(), $set->uncased),
        ];

        return json_encode($file, self::JSON)."\n";
    }

    /**
     * The recorded request of each case in a file, by case id, as {@see self::encode()} takes them.
     *
     * @return array<string, mixed>
     */
    public static function expects(string $text): array
    {
        $expects = [];

        foreach (self::cases($text) as $id => $case) {
            if (property_exists($case, 'expect')) {
                $expects[$id] = $case->expect;
            }
        }

        return $expects;
    }

    /**
     * How two texts of one domain's file differ, one line per case. Empty when they are the same text.
     *
     * @return list<string>
     */
    public static function differences(string $domain, string $committed, string $fresh): array
    {
        if ($committed === $fresh) {
            return [];
        }

        $was = self::cases($committed);
        $now = self::cases($fresh);
        $lines = [];

        foreach ($now as $id => $case) {
            if (! array_key_exists($id, $was)) {
                $lines[] = "{$id}: the committed corpus has no such case";
            } elseif (json_encode($was[$id], self::JSON) !== json_encode($case, self::JSON)) {
                $lines[] = "{$id}: the committed case is not the one recorded now";
            }
        }

        foreach (array_keys($was) as $id) {
            if (! array_key_exists($id, $now)) {
                $lines[] = "{$id}: the committed corpus holds a case that is no longer written";
            }
        }

        return $lines === [] ? ["{$domain}: the committed file differs outside its cases (their order, or the methods without one)"] : $lines;
    }

    /**
     * @return array<string, object>
     */
    private static function cases(string $text): array
    {
        $file = json_decode($text, false, 512, JSON_THROW_ON_ERROR);

        if (! is_object($file) || ! property_exists($file, 'cases') || ! is_array($file->cases)) {
            throw new InvalidArgumentException('A corpus file is an object holding a list of cases.');
        }

        $cases = [];

        foreach ($file->cases as $case) {
            if (! is_object($case) || ! property_exists($case, 'id') || ! is_string($case->id)) {
                throw new InvalidArgumentException('A corpus case is an object with an id.');
            }

            $cases[$case->id] = $case;
        }

        return $cases;
    }
}
