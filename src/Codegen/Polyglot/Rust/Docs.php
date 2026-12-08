<?php

namespace Splicewire\Beam\Codegen\Polyglot\Rust;

/**
 * Text from the API's description as a Rust doc comment.
 *
 * The text was written for people, not for `rustdoc`, which reads a doc comment as Markdown, follows `[name]` as a
 * link to an item, reads `<name>` as HTML and compiles a code block as a test. So outside a code span a bracket, an
 * angle bracket and a backslash are escaped, a bare URL becomes a link (a link the author wrote as Markdown to an
 * `http` address stays as it is), a backtick with no partner on its line is escaped, a line is indented by three
 * columns at most (four would start a code block), and every fenced block is marked `text`. What the text says is
 * kept; only what `rustdoc` would have made of it changes.
 *
 * A block quote and a list item hold blocks of their own, so both rules are kept after their markers too. A fence
 * that opens after a `>` or a list marker is written at the margin, marked `text`, and its lines lose the markers it
 * opened after: here a block is never left for `rustdoc` to find the end of inside a container. And the text after a
 * marker begins four columns on at most, because a fifth would start a code block there.
 *
 * A doc line is never measured against the line width: `rustfmt` leaves a comment as it is written.
 */
final class Docs
{
    /**
     * The comment lines for a text, one for each of its lines. An empty text has none.
     *
     * @return list<string>
     */
    public static function lines(int $indent, ?string $text, string $marker = '///'): array
    {
        $pad = Layout::pad($indent);

        return array_map(
            static fn (string $line): string => $line === '' ? $pad.$marker : $pad.$marker.' '.$line,
            self::markdown((string) $text),
        );
    }

    /** A code span that holds the text whatever backticks are in it. */
    public static function code(string $text): string
    {
        $text = (string) preg_replace('/\s+/', ' ', $text);

        preg_match_all('/`+/', $text, $runs);
        $fence = str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
        $pad = str_starts_with($text, '`') || str_ends_with($text, '`') || trim($text) === '' ? ' ' : '';

        return $fence.$pad.$text.$pad.$fence;
    }

    /**
     * @return list<string>
     */
    private static function markdown(string $text): array
    {
        // A tab is four columns here, as it is in Markdown, and `clippy` warns about one in a doc comment.
        $lines = array_map(
            static fn (string $line): string => rtrim(str_replace("\t", '    ', $line)),
            preg_split('/\r\n|\r|\n/', $text) ?: [],
        );

        while ($lines !== [] && $lines[0] === '') {
            array_shift($lines);
        }

        while ($lines !== [] && $lines[count($lines) - 1] === '') {
            array_pop($lines);
        }

        $out = [];
        $fence = null;
        $within = [];

        foreach ($lines as $line) {
            if ($fence !== null) {
                $inside = self::inside($line, $within);

                if ($inside !== null) {
                    $closes = preg_match('/^ {0,3}('.preg_quote($fence[0], '/').'{'.strlen($fence).',})$/', $inside) === 1;
                    $out[] = $closes ? $fence : $inside;
                    $fence = $closes ? null : $fence;

                    continue;
                }

                // The container the fence opened in has ended, and the fence with it: this line is read afresh.
                $out[] = $fence;
                $fence = null;
            }

            [$markers, $rest] = self::markers($line);

            // A line of backticks opens a fence only when nothing after them is a backtick: otherwise it is a code span.
            if (preg_match('/^ *(`{3,})[^`]*$/', $rest, $opening) === 1 || preg_match('/^ *(~{3,})/', $rest, $opening) === 1) {
                $fence = $opening[1];
                $within = self::container($markers, strspn($rest, ' '));
                $out[] = $fence.'text';

                continue;
            }

            $out[] = self::prose($markers, $rest);
        }

        // A fence the text never closes would take in whatever doc line follows it.
        return $fence === null ? $out : [...$out, $fence];
    }

    /**
     * The block-quote and list markers a line begins with, each with the spaces before it, and what follows them.
     *
     * This reads more than Markdown does (a number that could not start a list where it stands is still taken for a
     * marker), which is the safe side: what follows a marker is held to the rules for the start of a line.
     *
     * @return array{list<array{int, string}>, string}
     */
    private static function markers(string $line): array
    {
        $markers = [];

        while (preg_match('/^( *)(>|(?:[-+*]|\d{1,9}[.)])(?= |$))/', $line, $marker) === 1) {
            $markers[] = [strlen($marker[1]), $marker[2]];
            $line = substr($line, strlen($marker[0]));
        }

        return [$markers, $line];
    }

    /**
     * What each later line of a block has to begin with to be inside the containers the block opened in: `>` for a
     * block quote, and for a list item the number of columns its text began at.
     *
     * @param  list<array{int, string}>  $markers
     * @return list<int|null>
     */
    private static function container(array $markers, int $gap): array
    {
        $within = [];

        foreach ($markers as $at => [$spaces, $marker]) {
            if ($marker === '>') {
                $within[] = null;

                continue;
            }

            // A block quote's marker takes the space after it, and a list marker with nothing after it, or with more
            // than four spaces, takes one.
            $before = $at > 0 && $markers[$at - 1][1] === '>' ? max(0, $spaces - 1) : $spaces;
            $after = $markers[$at + 1][0] ?? $gap;

            $within[] = $before + strlen($marker) + ($after === 0 || $after > 4 ? 1 : $after);
        }

        return $within;
    }

    /**
     * A line of a block without the markers of the containers the block opened in, or null when the line is outside
     * one of them.
     *
     * @param  list<int|null>  $within
     */
    private static function inside(string $line, array $within): ?string
    {
        foreach ($within as $columns) {
            if ($columns === null) {
                if (preg_match('/^ {0,3}> ?/', $line, $quote) !== 1) {
                    return null;
                }

                $line = substr($line, strlen($quote[0]));

                continue;
            }

            // A blank line is inside a list item whatever it is indented by.
            if ($line === '') {
                return '';
            }

            if (strspn($line, ' ') < $columns) {
                return null;
            }

            $line = substr($line, $columns);
        }

        return $line;
    }

    /**
     * @param  list<array{int, string}>  $markers
     */
    private static function prose(array $markers, string $rest): string
    {
        // Four columns of indent would be a code block at the start of a line, and five after a marker, which takes
        // the first of them.
        $lead = '';

        foreach ($markers as $at => [$spaces, $marker]) {
            $lead .= str_repeat(' ', min($at === 0 ? 3 : 4, $spaces)).$marker;
        }

        $spaces = strspn($rest, ' ');
        $lead .= str_repeat(' ', min($markers === [] ? 3 : 4, $spaces));

        // Even entries are text, odd entries are runs of backticks.
        $parts = preg_split('/(`+)/', substr($rest, $spaces), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $count = count($parts);
        $out = '';

        for ($at = 0; $at < $count; $at++) {
            if ($at % 2 === 0) {
                $out .= self::escaped($parts[$at]);

                continue;
            }

            $closing = null;
            for ($next = $at + 2; $next < $count; $next += 2) {
                if ($parts[$next] === $parts[$at]) {
                    $closing = $next;

                    break;
                }
            }

            if ($closing === null) {
                $out .= str_replace('`', '\\`', $parts[$at]);

                continue;
            }

            $out .= implode('', array_slice($parts, $at, $closing - $at + 1));
            $at = $closing;
        }

        return $lead.$out;
    }

    private static function escaped(string $text): string
    {
        // A link the author already wrote as Markdown is kept as one: `<https://…>` and `[words](https://…)`.
        $parts = preg_split('~(<https?://[^\s<>]+>|\[[^\[\]]+\]\(https?://(?:[^\s()<>]|\([^\s()<>]*\))+\))~', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $out = '';

        foreach ($parts as $at => $part) {
            if ($at % 2 === 0) {
                $out .= self::plain($part);

                continue;
            }

            $words = $part[0] === '[' ? (int) strpos($part, '](') : 0;

            $out .= $words === 0 ? $part : '['.strtr(substr($part, 1, $words - 1), ['\\' => '\\\\', '<' => '\\<']).substr($part, $words);
        }

        return $out;
    }

    private static function plain(string $text): string
    {
        $text = strtr($text, ['\\' => '\\\\', '[' => '\\[', ']' => '\\]', '<' => '\\<']);

        // Every bracket now follows a backslash, so a URL ends at the first backslash.
        return (string) preg_replace_callback('~\bhttps?://[^\s<>\\\\]+~', static function (array $match): string {
            $url = $match[0];

            // What ends a sentence, or closes a bracket the URL did not open, is not part of the address.
            do {
                $before = $url;
                $url = rtrim($url, '.,;:!?\'"*_');

                if (str_ends_with($url, ')') && substr_count($url, ')') > substr_count($url, '(')) {
                    $url = substr($url, 0, -1);
                }
            } while ($url !== $before);

            return '<'.$url.'>'.substr($match[0], strlen($url));
        }, $text);
    }
}
