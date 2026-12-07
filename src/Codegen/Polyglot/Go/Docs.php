<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

/**
 * Text from the API's description as a Go doc comment, written the way `gofmt` leaves one.
 *
 * The text was written for people, not for `gofmt`, which rewrites a doc comment it reads another way. The committed
 * files are the emitter's bytes and `gofmt -l` has to print nothing for them, so the text is written in the form
 * `gofmt` would have given it:
 *
 * - white space is single spaces and line ends, and no line is indented, so nothing is a code block or a list;
 * - a `# ` heading, and a line `gofmt` takes for a heading of the old kind, is written `# …`;
 * - a doubled backtick or apostrophe is written as the curly quote `gofmt` makes of it. Every pair is, a run of three
 *   backticks included: what `gofmt` does inside a longer run depends on where the run sits in the text;
 * - link definitions (`[text]: url`) go last, the ones the text uses before the ones it does not;
 * - a text that holds nothing but link definitions is not written.
 *
 * One rule is `go vet`'s: a line that begins `+build` or `go:build` is a misplaced or malformed build constraint to
 * it, so the line gets a backslash in front.
 *
 * What the text says is kept; the lines are not wrapped again. `gofmt` decides what a heading of the old kind is with
 * the Unicode tables of the Go that runs it, and this class with PHP's, so the two can part on a letter one of them
 * does not know yet.
 */
final class Docs
{
    /** The schemes a link definition's address can have. */
    private const array SCHEMES = ['file', 'ftp', 'gopher', 'http', 'https', 'mailto', 'nntp'];

    /**
     * The comment lines for the texts, each text a paragraph of its own. A text that is null or empty leaves no line.
     *
     * @return list<string>
     */
    public static function lines(int $tabs, ?string ...$texts): array
    {
        $pad = str_repeat("\t", $tabs);
        $given = array_filter($texts, static fn (?string $text): bool => $text !== null && $text !== '');

        return array_map(
            static fn (string $line): string => $line === '' ? $pad.'//' : $pad.'// '.$line,
            self::written(implode("\n\n", $given)),
        );
    }

    /**
     * @return list<string>
     */
    private static function written(string $text): array
    {
        [$blocks, $definitions] = self::blocks(self::plain($text));

        if ($blocks === []) {
            return [];
        }

        $lines = [];
        $labels = [];
        $last = count($blocks) - 1;

        foreach ($blocks as $at => $block) {
            if ($at > 0) {
                $lines[] = '';
            }

            $heading = count($block) === 1 ? self::heading($block[0], $at > 0 && ($at < $last || $definitions !== [])) : null;

            if ($heading !== null) {
                $lines[] = $heading;

                continue;
            }

            $paragraph = array_map(
                static fn (string $line): string => preg_match('/^(?:\+build|go:build)(?: |$)/D', $line) === 1 ? '\\'.$line : $line,
                $block,
            );

            array_push($lines, ...$paragraph);
            array_push($labels, ...self::labels(implode("\n", $paragraph)));
        }

        // The first definition of a text is the one a label reaches; a later one of the same text is never used.
        $first = [];

        foreach ($definitions as $at => [$label]) {
            $first[$label] ??= $at;
        }

        $used = [];

        foreach ($labels as $label) {
            if (isset($first[$label])) {
                $used[$first[$label]] = true;
            }
        }

        foreach ([true, false] as $group) {
            $of = array_filter($definitions, static fn (int $at): bool => isset($used[$at]) === $group, ARRAY_FILTER_USE_KEY);

            if ($of === []) {
                continue;
            }

            $lines[] = '';

            foreach ($of as [$label, $url]) {
                $lines[] = "[{$label}]: {$url}";
            }
        }

        return $lines;
    }

    /** The text with nothing in it a Go file cannot hold, one kind of white space, and every doubled quote curled. */
    private static function plain(string $text): string
    {
        $text = str_replace("\u{FEFF}", '', mb_scrub($text, 'UTF-8'));
        $text = (string) preg_replace('/\r\n?/', "\n", $text);
        $text = (string) preg_replace('/(?!\n)[\p{Z}\p{Cc}]/u', ' ', $text);

        return str_replace(['``', "''"], ['“', '”'], $text);
    }

    /**
     * The paragraphs of a text, and apart from them the link definitions of every paragraph that is nothing else.
     *
     * @return array{0: list<list<string>>, 1: list<array{0: string, 1: string}>}
     */
    private static function blocks(string $text): array
    {
        $paragraphs = [];
        $open = [];

        foreach ([...explode("\n", $text), ''] as $line) {
            $line = trim($line, ' ');

            if ($line !== '') {
                $open[] = $line;

                continue;
            }

            if ($open !== []) {
                $paragraphs[] = $open;
                $open = [];
            }
        }

        $blocks = [];
        $definitions = [];

        foreach ($paragraphs as $paragraph) {
            $defined = array_map(self::definition(...), $paragraph);

            if (in_array(null, $defined, true)) {
                $blocks[] = $paragraph;
            } else {
                array_push($definitions, ...$defined);
            }
        }

        return [$blocks, $definitions];
    }

    /**
     * A line as a link definition, `[text]: url`: its text and its address. Null when the line is not one.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function definition(string $line): ?array
    {
        $at = $line[0] === '[' ? strpos($line, ']:') : false;

        if ($at === false || $at + 3 >= strlen($line) || $line[$at + 2] !== ' ') {
            return null;
        }

        $url = trim(substr($line, $at + 3), ' ');
        $scheme = strstr($url, '://', true);

        return $scheme !== false && in_array($scheme, self::SCHEMES, true) ? [substr($line, 1, $at - 1), $url] : null;
    }

    /**
     * A paragraph of one line as a heading. Null when the line is not one.
     *
     * @param  bool  $between  the line has a paragraph before it and something after it, which a heading of the old
     *                         kind needs
     */
    private static function heading(string $line, bool $between): ?string
    {
        if (strlen($line) >= 2 && $line[0] === '#' && $line[1] === ' ') {
            return '# '.trim(substr($line, 1), ' ');
        }

        return $between && self::old($line) ? '# '.$line : null;
    }

    /**
     * Whether `gofmt` takes a line for a heading of the old kind: a capital first, a letter or a digit last, none of
     * the punctuation a sentence has, an apostrophe only before a possessive `s`, and a full stop only inside a word.
     */
    private static function old(string $line): bool
    {
        return preg_match('/^\p{Lu}/u', $line) === 1
            && preg_match('/[\p{L}\p{Nd}]$/Du', $line) === 1
            && preg_match('/[;:!?+*\/=\[\]{}_^°&§~%#@<">\\\\]/u', $line) !== 1
            && preg_match("/'(?!s(?: |$))/D", $line) !== 1
            && preg_match('/\.(?: |$)/D', $line) !== 1;
    }

    /**
     * The link labels of a paragraph as `gofmt` finds them: what stands between a `[` and the next `]`, without any
     * `[` in between, and with what an earlier `[` that was not closed had gathered.
     *
     * @return list<string>
     */
    private static function labels(string $text): array
    {
        $labels = [];
        $open = false;
        $label = '';

        foreach (str_split($text) as $byte) {
            if ($byte === '[') {
                $open = true;

                continue;
            }

            if ($byte === ']') {
                if ($open) {
                    $labels[] = $label;
                }

                $open = false;
                $label = '';

                continue;
            }

            if ($open) {
                $label .= $byte === "\n" ? ' ' : $byte;
            }
        }

        return $labels;
    }
}
