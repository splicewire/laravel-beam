<?php

/*
 * The `polyglot:rust-layout` command (`composer polyglot:rust-layout`): prove that every layout the Rust emitter's
 * Layout class writes is one the installed `rustfmt` leaves alone.
 *
 * The Rust client's files are committed as the emitter writes them and no formatter runs on them, so Layout has to
 * break lines where `rustfmt` does. This sweeps each shape, at each indent it is written at, across the widths where a
 * break rule changes, runs `rustfmt --edition 2024` over a copy and compares. A shape Layout refuses is counted and not
 * formatted: refusing is the answer wherever no rule was measured. Controls that are laid out wrongly on purpose must
 * all be changed, so a `rustfmt` that formatted nothing cannot pass.
 *
 * It needs `rustfmt` on the PATH and exits 2 naming the install when it is missing. It writes only to a temporary
 * directory. `--show=N` prints the first N differences; `--only=<text>` keeps the groups whose name holds the text.
 */

use Splicewire\Beam\Codegen\Polyglot\Rust\Layout;
use Splicewire\Beam\Codegen\Polyglot\Rust\TypeText;
use Splicewire\Beam\Codegen\Polyglot\Rust\Unlayoutable;

require __DIR__.'/../vendor/autoload.php';

$show = 0;
$only = null;

foreach (array_slice($argv, 1) as $flag) {
    if (str_starts_with($flag, '--show=')) {
        $show = (int) substr($flag, 7);
    }

    if (str_starts_with($flag, '--only=')) {
        $only = substr($flag, 7);
    }
}

exec('rustfmt --version 2>&1', $versionOutput, $versionStatus);

if ($versionStatus !== 0) {
    fwrite(STDERR, "rust layout: `rustfmt` is not on the PATH. Install Rust (https://rustup.rs) and run this again.\n");
    exit(2);
}

$ident = static function (int $length): string {
    if ($length < 1) {
        throw new LogicException("a case asks for an identifier of {$length} characters");
    }

    return substr(str_repeat('abcdefghij', intdiv($length, 10) + 1), 0, $length);
};
$type = static fn (int $length): string => ucfirst($ident($length));
$pad = Layout::pad(...);

/** The blocks that put a statement, an item, a field or a match arm at an indent. */
$inside = [
    'statement' => [
        4 => [['fn case() {'], ['}']],
        8 => [['impl Case {', '    fn case(&self) {'], ['    }', '}']],
        12 => [['fn case() {', '    match value {', '        "a" => {'], ['            touch();', '        }', '        _ => {}', '    }', '}']],
    ],
    'item' => [
        0 => [[], []],
        4 => [['impl Case {'], ['}']],
        8 => [['mod inner {', '    impl Case {'], ['    }', '}']],
    ],
    'field' => [
        4 => [['struct Case {'], ['}']],
    ],
    'arm' => [
        8 => [['fn case() {', '    match value {'], ['    }', '}']],
        12 => [['impl Case {', '    fn case(&self) {', '        match value {'], ['        }', '    }', '}']],
    ],
];

/** @var list<array{group: string, label: string, text: ?string}> $cases */
$cases = [];

/**
 * @param  callable(int): list<string>  $lines  the lines for an indent; throws Unlayoutable when Layout refuses
 */
$add = static function (string $group, string $label, string $where, int $indent, callable $lines, array $after = []) use (&$cases, $inside, $pad): void {
    [$open, $close] = $inside[$where][$indent];

    try {
        $text = implode("\n", [...$open, ...$lines($indent), ...array_map(static fn (string $line): string => $pad($indent).$line, $after), ...$close]);
    } catch (Unlayoutable) {
        $text = null;
    }

    $cases[] = ['group' => "{$group}, indent {$indent}", 'label' => $label, 'text' => $text];
};

/** The identifier that makes `$before<identifier>$after` exactly `$width` columns at `$indent`. */
$fill = static fn (int $width, int $indent, string $before, string $after): int => $width - $indent - strlen($before.$after);

$body = ['    touch();', '}'];

// Calls that are a statement.
foreach ([4, 8] as $indent) {
    foreach (range(90, 110) as $width) {
        $add('method call, one argument, ?;', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.body', ['&input.'.$ident($fill($width, $i, 'request.body(&input.', ')?;'))], '?;'));
        $add('method call, one argument, ;', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.refusal', [$ident($fill($width, $i, 'request.refusal(', ');'))]));
        $add('method call, one string, ?;', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'found.requires', ['"'.$ident($fill($width, $i, 'found.requires("', '")?;')).'"'], '?;'));
        $add('method call, one string, ;', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'refusal.requires', ['"'.$ident($fill($width, $i, 'refusal.requires("', '");')).'"']));
        $add('method call, long name, two arguments, ?;', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.'.$ident($fill($width, $i, 'request.', '("abcdefghijabcdefg", &input.abcdefghijab)?;')), ['"abcdefghijabcdefg"', '&input.abcdefghijab'], '?;'));
        $add('method call, long name, two arguments, ;', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.'.$ident($fill($width, $i, 'request.', '("abcdefghijabcdefg", &input.abcdefghijab);')), ['"abcdefghijabcdefg"', '&input.abcdefghijab']));
        $add('path call, one argument, ?;', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'runtime::check', ['&input.'.$ident($fill($width, $i, 'runtime::check(&input.', ')?;'))], '?;'));
        $add('path call, long name, three arguments, ?;', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'runtime::'.$ident($fill($width, $i, 'runtime::', '("abcdefgh", &mut input.abcdefgh, "abcde")?;')), ['"abcdefgh"', '&mut input.abcdefgh', '"abcde"'], '?;'));
        $add('path call, long name, short arguments', "line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'runtime::'.$ident($fill($width, $i, 'runtime::', '(id, input);')), ['id', 'input']));
    }

    foreach (range(52, 70) as $arguments) {
        $add('method call, two arguments, ?;', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.member', ['"name"', '&input.'.$ident($arguments - strlen('"name", &input.'))], '?;'));
        $add('method call, two arguments, ;', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.query_opt', ['"'.$ident($arguments - strlen('"", &input.page')).'"', '&input.page']));
        $add('method call, three arguments, ?;', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.member_or', ['"name"', '&input.'.$ident($arguments - strlen('"name", &input., "html"')), '"html"'], '?;'));
        $add('path call, three arguments, ?;', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::call($i, 'runtime::bind', ['"name"', '&mut input.'.$ident($arguments - strlen('"name", &mut input., "value"')), '"value"'], '?;'));
    }

    foreach ([80, 96, 100, 101, 104, 120] as $width) {
        $add('method call, one argument line too long', "argument line {$width}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.member', ['"name"', '&input.'.$ident($fill($width, $i + 4, '&input.', ','))], '?;'));
    }
}

// Calls bound to a name.
foreach ([4, 8] as $indent) {
    foreach (range(90, 122) as $width) {
        $add('let, path call, short arguments, ?;', "line {$width}", 'statement', $indent, fn ($i) => Layout::let($i, 'request', $ident($fill($width, $i, 'let request = ', '(id, input)?;')), ['id', 'input'], '?;'));
        $add('let, path call, one argument, ;', "line {$width}", 'statement', $indent, fn ($i) => Layout::let($i, 'mut refusal', 'types::'.$type($fill($width, $i, 'let mut refusal = types::', '::refusal(422);')).'::refusal', ['422']));
        $add('let, path call, one string, ;', "line {$width}", 'statement', $indent, fn ($i) => Layout::let($i, 'mut request', 'runtime::Request::get', ['"'.$ident($fill($width, $i, 'let mut request = runtime::Request::get("', '");')).'"']));
        $add('let, method call, one string, ?;', "line {$width}", 'statement', $indent, fn ($i) => Layout::let($i, 'found', 'response.find_at', ['"'.$ident($fill($width, $i, 'let found = response.find_at("', '")?;')).'"'], '?;'));
        $add('let, method call, one string, ;', "line {$width}", 'statement', $indent, fn ($i) => Layout::let($i, 'found', 'response.find_at', ['"'.$ident($fill($width, $i, 'let found = response.find_at("', '");')).'"']));
    }

    foreach (range(28, 100) as $arguments) {
        $add('let, new request', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::let($i, 'mut request', 'runtime::Request::new', ['runtime::Method::Delete', '"'.$ident($arguments - strlen('runtime::Method::Delete, ""')).'"']));
    }

    foreach (range(52, 70) as $arguments) {
        $add('let, path call, three arguments, ?;', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::let($i, 'request', 'update_fragment', ['id', $ident($arguments - strlen('id, , input')), 'input'], '?;'));
    }
}

// Function signatures.
foreach ([0, 4, 8] as $indent) {
    foreach (range(84, 108) as $width) {
        $add('signature, two parameters', "line {$width}", 'item', $indent, fn ($i) => Layout::signature($i, 'pub async fn update', ['&self', 'id: &str'], 'Result<types::'.$type($fill($width, $i, 'pub async fn update(&self, id: &str) -> Result<types::', ', runtime::Error> {')).', runtime::Error>'), $body);
        $add('signature, closing line', "closing line {$width}", 'item', $indent, fn ($i) => Layout::signature($i, 'pub async fn update', ['&self', 'id: &str', 'input: UpdateInput'], 'Result<types::'.$type($fill($width, $i, ') -> Result<types::', ', runtime::Error> {')).', runtime::Error>'), $body);
        $add('signature, self only', "line {$width}", 'item', $indent, fn ($i) => Layout::signature($i, 'pub async fn '.$ident($fill($width, $i, 'pub async fn ', '(&self) -> Result<runtime::Response, runtime::Error> {')), ['&self'], 'Result<runtime::Response, runtime::Error>'), $body);
    }
}

foreach (range(84, 108) as $width) {
    $add('signature, no parameters', "line {$width}", 'item', 0, fn ($i) => Layout::signature($i, 'pub fn '.$ident($fill($width, $i, 'pub fn ', '() -> Result<runtime::Request, runtime::Error> {')), [], 'Result<runtime::Request, runtime::Error>'), $body);
    $add('signature, one parameter', "line {$width}", 'item', 0, fn ($i) => Layout::signature($i, 'pub fn '.$ident($fill($width, $i, 'pub fn ', '(input: Input) -> Result<runtime::Request, runtime::Error> {')), ['input: Input'], 'Result<runtime::Request, runtime::Error>'), $body);
    $add('signature, constructor', "line {$width}", 'item', 4, fn ($i) => Layout::signature($i, 'pub fn new', ['name: String', $ident($fill($width, $i, 'pub fn new(name: String, ', ': i64) -> Self {')).': i64'], 'Self'), $body);
}

// Fields of a struct.
foreach (range(92, 108) as $width) {
    $add('field, plain type', "line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub '.$ident($fill($width, $i, 'pub ', ': String,')), TypeText::of('String')));
    $add('field, one generic', "line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub name', TypeText::of('Option', TypeText::of($type($fill($width, $i, 'pub name: Option<', '>,'))))));
    $add('field, one generic, type line', "type line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub name', TypeText::of('Option', TypeText::of($type($fill($width, $i + 4, 'Option<', '>,'))))));
    $add('field, nested generic, type line', "type line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub name', TypeText::of('Option', TypeText::of('Vec', TypeText::of($type($fill($width, $i + 4, 'Option<Vec<', '>>,')))))));
    $add('field, nested generic, inner line', "inner line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub name', TypeText::of('Option', TypeText::of('Vec', TypeText::of($type($fill($width, $i + 4, 'Vec<', '>,')))))));
    $add('field, map, type line', "type line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub name', TypeText::of('Option', TypeText::of('std::collections::BTreeMap', TypeText::of('String'), TypeText::of($type($fill($width, $i + 4, 'Option<std::collections::BTreeMap<String, ', '>>,')))))));
    $add('field, map, inner line', "inner line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub name', TypeText::of('Option', TypeText::of('std::collections::BTreeMap', TypeText::of('String'), TypeText::of($type($fill($width, $i + 4, 'std::collections::BTreeMap<String, ', '>,')))))));
    $add('field, map of lists, innermost line', "innermost line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub name', TypeText::of('Option', TypeText::of('std::collections::BTreeMap', TypeText::of('String'), TypeText::of('Vec', TypeText::of($type($fill($width, $i + 8, 'Vec<', '>,'))))))));
    $add('field, plain type, type line', "type line {$width}", 'field', 4, fn ($i) => Layout::field($i, 'pub name', TypeText::of($type($fill($width, $i + 4, '', ',')))));
    $add('attribute, rename', "line {$width}", 'field', 4, fn ($i) => [...Layout::attribute($i, 'serde', 'rename = "'.$ident($fill($width, $i, '#[serde(rename = "', '")]')).'"'), $pad($i).'pub name: String,']);
    $add('attribute, rename, argument line', "argument line {$width}", 'field', 4, fn ($i) => [...Layout::attribute($i, 'serde', 'rename = "'.$ident($fill($width, $i + 4, 'rename = "', '"')).'"'), $pad($i).'pub name: String,']);
}

// Match arms.
foreach ([8, 12] as $indent) {
    foreach (range(92, 108) as $width) {
        $add('arm, variant to string', "line {$width}", 'arm', $indent, fn ($i) => Layout::arm($i, 'Self::'.$type($fill($width, $i, 'Self::', ' => "value",')), '"value"'));
        $add('arm, string to variant', "line {$width}", 'arm', $indent, fn ($i) => Layout::arm($i, '"'.$ident($fill($width, $i, '"', '" => Self::Variant,')).'"', 'Self::Variant'));
        $add('arm, variant to long string', "line {$width}", 'arm', $indent, fn ($i) => Layout::arm($i, 'Self::Variant', '"'.$ident($fill($width, $i, 'Self::Variant => "', '",')).'"'));
        $add('arm, variant to variant', "line {$width}", 'arm', $indent, fn ($i) => Layout::arm($i, 'Self::'.$type($fill($width, $i, 'Self::', ' => Self::Unknown(value),')), 'Self::Unknown(value)'));
    }
}

// Struct literals.
foreach (range(10, 26) as $fields) {
    $add('literal, shorthand fields', "fields {$fields}", 'statement', 8, fn ($i) => Layout::literal($i, 'Self', [$ident($fields - 3), 'b']));
    $add('literal, one field', "fields {$fields}", 'statement', 8, fn ($i) => Layout::literal($i, 'Self', [$ident($fields)]));
    $add('literal, a field with a value', "fields {$fields}", 'statement', 8, fn ($i) => Layout::literal($i, 'Self', [$ident($fields - strlen(', b: None')), 'b: None']));
}

foreach (range(92, 108) as $width) {
    $add('literal, long type', "line {$width}", 'statement', 8, fn ($i) => Layout::literal($i, $ident($fill($width, $i, '', '::Service { client: self }')).'::Service', ['client: self']));
    $add('literal, long field line', "field line {$width}", 'statement', 8, fn ($i) => Layout::literal($i, 'Self', [$ident($fill($width, $i + 4, '', ',')), 'b: None']));
}

// Impl headers.
foreach (range(92, 108) as $width) {
    $add('impl, deserialize', "line {$width}", 'item', 0, fn ($i) => Layout::implementation($i, "<'de> serde::Deserialize<'de>", $type($fill($width, $i, "impl<'de> serde::Deserialize<'de> for ", ' {'))), ['    const A: i64 = 1;', '}']);
    $add('impl, serialize', "line {$width}", 'item', 0, fn ($i) => Layout::implementation($i, ' serde::Serialize', $type($fill($width, $i, 'impl serde::Serialize for ', ' {'))), ['    const A: i64 = 1;', '}']);
    $add('impl, scalar', "line {$width}", 'item', 0, fn ($i) => Layout::implementation($i, ' runtime::Scalar', $type($fill($width, $i, 'impl runtime::Scalar for ', ' {'))), ['    const A: i64 = 1;', '}']);
}

// Lines with no break rule: Layout::line refuses past the width, and rustfmt has nothing to do below it.
foreach (range(96, 104) as $width) {
    $add('line, struct header', "line {$width}", 'item', 0, fn ($i) => [Layout::line($i, 'pub struct '.$type($fill($width, $i, 'pub struct ', ' {')).' {')], ['    pub name: String,', '}']);
    $add('line, enum header', "line {$width}", 'item', 0, fn ($i) => [Layout::line($i, 'pub enum '.$type($fill($width, $i, 'pub enum ', ' {')).' {')], ['    Variant,', '}']);
    $add('line, inherent impl header', "line {$width}", 'item', 0, fn ($i) => [Layout::line($i, 'impl '.$type($fill($width, $i, 'impl ', ' {')).' {')], ['    const A: i64 = 1;', '}']);
    $add('line, variant', "line {$width}", 'item', 0, fn ($i) => ['pub enum Case {', Layout::line($i + 4, $type($fill($width, $i + 4, '', ',')).',')], ['}']);
}

// Struct literals bound to a name, as the replay table writes a method's input inside a match arm.
foreach (range(10, 26) as $fields) {
    $add('bound literal, shorthand fields', "fields {$fields}", 'statement', 12, fn ($i) => Layout::bound($i, 'input', 'Case', [$ident($fields - 3), 'b']));
    $add('bound literal, one field', "fields {$fields}", 'statement', 12, fn ($i) => Layout::bound($i, 'input', 'api::things::Case', [$ident($fields)]));
    $add('bound literal, a field with a value', "fields {$fields}", 'statement', 12, fn ($i) => Layout::bound($i, 'input', 'api::things::Case', [$ident($fields - strlen(', b: None')), 'b: None']));
}

foreach (range(92, 108) as $width) {
    $add('bound literal, long type, narrow fields', "line {$width}", 'statement', 12, fn ($i) => Layout::bound($i, 'input', 'api::'.$type($fill($width, $i, 'let input = api::', ' { a, b };')), ['a', 'b']));
    $add('bound literal, opening line', "opening line {$width}", 'statement', 12, fn ($i) => Layout::bound($i, 'input', 'api::'.$type($fill($width, $i, 'let input = api::', ' {')), ['name: given.required("name")?', 'note: None']));
    $add('bound literal, field line, a call', "field line {$width}", 'statement', 12, fn ($i) => Layout::bound($i, 'input', 'api::things::Case', [$ident($fill($width, $i + 4, '', ': given.optional("name")?,')).': given.optional("name")?', 'b: None']));
    $add('bound literal, field line, a string', "field line {$width}", 'statement', 12, fn ($i) => Layout::bound($i, 'input', 'api::things::Case', ['name: replay::fixed("'.$ident($fill($width, $i + 4, 'name: replay::fixed("', '")?,')).'")?', 'b: None']));
    $add('bound literal, field line, a name', "field line {$width}", 'statement', 12, fn ($i) => Layout::bound($i, 'input', 'api::things::Case', [$ident($fill($width, $i + 4, '', ': None,')).': None', 'b: given.file("file")?']));
}

/**
 * Names and borrows of names, none wider than `$widest`, that are `$total` columns when joined by `, `.
 *
 * @return list<string>
 */
$names = static function (int $total, int $widest = Layout::PACKED) use ($ident): array {
    $count = intdiv($total + 2 + $widest + 1, $widest + 2);
    $sum = $total - 2 * ($count - 1);
    $list = [];

    for ($index = 0; $index < $count; $index++) {
        $width = intdiv($sum, $count) + ($index < $sum % $count ? 1 : 0);
        $list[] = $index % 3 === 2 ? $ident($width) : '&'.$ident($width - 1);
    }

    if (strlen(implode(', ', $list)) !== $total || max(array_map(strlen(...), $list)) > $widest) {
        throw new LogicException("a case asks for names {$total} wide, none over {$widest}");
    }

    return $list;
};

// Lists of short names, which rustfmt packs on one line where a wider argument would give each its own.
foreach ([4, 12] as $indent) {
    foreach (range(52, 70) as $arguments) {
        $add('let, method call, short names, ;', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::let($i, 'call', 'service.deep', $names($arguments)));
        $add('method call, short names, ?;', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::call($i, 'request.deep', $names($arguments), '?;'));
        $add('path call, short names, ;', "arguments {$arguments}", 'statement', $indent, fn ($i) => Layout::call($i, 'runtime::deep', $names($arguments)));
    }

    foreach (range(92, 108) as $width) {
        $add('let, method call, short names, packed line', "packed line {$width}", 'statement', $indent, fn ($i) => Layout::let($i, 'call', 'service.deep', $names($width - ($i + 4) - 1)));
    }

    foreach (range(6, 14) as $widest) {
        $add('let, method call, short names and one of a width', "widest {$widest}", 'statement', $indent, fn ($i) => Layout::let($i, 'call', 'service.deep', [...$names(60, 9), '&'.$ident($widest - 1)]));
        $add('let, method call, short names and one name of a width', "widest {$widest}", 'statement', $indent, fn ($i) => Layout::let($i, 'call', 'service.deep', [$ident($widest), ...$names(60, 9)]));
    }
}

// Controls: wrong on purpose, written without Layout. rustfmt must change every one.
$control = static function (string $label, array $lines) use (&$cases): void {
    $cases[] = ['group' => 'control', 'label' => $label, 'text' => implode("\n", $lines)];
};
$control('a call broken that fits on one line', ['fn case() {', '    request.member(', '        "name",', '        &input.name,', '    )?;', '}']);
$control('a call on one line with arguments 61 wide', ['fn case() {', '    request.member("name", &input.'.$ident(61 - strlen('"name", &input.')).')?;', '}']);
$control('a method call ending ?; on one line at 99', ['fn case() {', '    request.body(&input.'.$ident(99 - strlen('    request.body(&input.)?;')).')?;', '}']);
$control('a field on one line at 101', ['struct Case {', '    pub '.$ident(101 - strlen('    pub : String,')).': String,', '}']);
$control('an attribute on one line at 100', ['struct Case {', '    #[serde(rename = "'.$ident(100 - strlen('    #[serde(rename = "")]')).'")]', '    pub name: String,', '}']);
$control('a bound literal on one line with fields 19 wide', ['fn case() {', '    let input = Case { '.$ident(16).', b };', '}']);
$control('a bound literal broken with fields 18 wide', ['fn case() {', '    let input = Case {', '        '.$ident(15).',', '        b,', '    };', '}']);
$control('short names one to a line', ['fn case() {', '    let call = service.deep(', ...array_map(static fn (string $name): string => "        &path_{$name},", ['a', 'b', 'c', 'd', 'e', 'f', 'g']), '    );', '}']);
$control('short names packed that fit the line of the call', ['fn case() {', '    let call = service.deep(', '        &path_a, &path_b,', '    );', '}']);
$control('names 11 wide packed on one line', ['fn case() {', '    let call = service.deep(', '        '.implode(', ', array_fill(0, 6, '&'.$ident(10))).',', '    );', '}']);
$control('a literal on one line with fields 19 wide', ['impl Case {', '    fn new() -> Self {', '        Self { '.$ident(16).', b }', '    }', '}']);
$control('a closing line that keeps its brace at 97, indent 4', ['impl Case {', '    pub async fn update(', '        &self,', '        id: &str,', '        input: UpdateInput,', '    ) -> Result<types::'.$type(97 - strlen('    ) -> Result<types::, runtime::Error> {')).', runtime::Error> {', '        touch();', '    }', '}']);

// Module order: the `mod` lines as Layout orders them, against a file of the same lines in reverse.
$modules = ['zeta', 'types', 'r#type', 'type_a', 'tenant_broker', 'tags', 'enums', 'b9x', 'b1x', 'b10x', 'auth', 'alpha', 'ab', 'a_b', 'a2', 'a10', 'a02', 'a'];

$work = sys_get_temp_dir().'/beam-rust-layout-'.bin2hex(random_bytes(6));
mkdir($work.'/modules', 0777, true);

foreach ($modules as $module) {
    file_put_contents($work.'/modules/'.(str_starts_with($module, 'r#') ? substr($module, 2) : $module).'.rs', '');
}

$ordered = implode("\n", array_map(static fn (string $module): string => "pub mod {$module};", Layout::modules($modules)))."\n";
file_put_contents($work.'/modules/mod.rs', implode("\n", array_map(static fn (string $module): string => "pub mod {$module};", $modules))."\n");

$source = '';

foreach ($cases as $number => $case) {
    if ($case['text'] !== null) {
        $source .= "// CASE {$number}\n".$case['text']."\n\n";
    }
}

file_put_contents($work.'/cases.rs', $source);

$failed = static function (string $message) use ($work): never {
    fwrite(STDERR, "rust layout: {$message}\n");
    array_map(unlink(...), [...glob($work.'/modules/*') ?: [], ...glob($work.'/*.rs') ?: []]);
    @rmdir($work.'/modules');
    @rmdir($work);
    exit(2);
};

exec('rustfmt --edition 2024 '.escapeshellarg($work.'/cases.rs').' '.escapeshellarg($work.'/modules/mod.rs').' 2>&1', $output, $status);

if ($status !== 0) {
    $failed("rustfmt did not format the cases, so there is no reading:\n".implode("\n", array_slice($output, 0, 12)));
}

$parts = preg_split('/^\/\/ CASE (\d+)\n/m', (string) file_get_contents($work.'/cases.rs'), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
$formatted = [];

for ($part = 1; $part < count($parts); $part += 2) {
    $formatted[(int) $parts[$part]] = rtrim($parts[$part + 1]);
}

$modulesAfter = (string) file_get_contents($work.'/modules/mod.rs');
array_map(unlink(...), [...glob($work.'/modules/*') ?: [], ...glob($work.'/*.rs') ?: []]);
rmdir($work.'/modules');
rmdir($work);

/** @var array<string, array{written: int, refused: list<string>, changed: list<array{string, string, string}>}> $groups */
$groups = [];

foreach ($cases as $number => $case) {
    $groups[$case['group']] ??= ['written' => 0, 'refused' => [], 'changed' => []];

    if ($case['text'] === null) {
        $groups[$case['group']]['refused'][] = $case['label'];

        continue;
    }

    $groups[$case['group']]['written']++;

    if (($formatted[$number] ?? null) !== $case['text']) {
        $groups[$case['group']]['changed'][] = [$case['label'], $case['text'], $formatted[$number] ?? '(missing)'];
    }
}

/** `line 96, line 97, line 101` as `line 96-97, 101`. */
$ranges = static function (array $labels): string {
    $byWord = [];

    foreach ($labels as $label) {
        preg_match('/^(.*) (\d+)$/', $label, $match);
        $byWord[$match[1]][] = (int) $match[2];
    }

    $out = [];

    foreach ($byWord as $word => $numbers) {
        sort($numbers);
        $runs = [];
        $start = $previous = array_shift($numbers);

        foreach ([...$numbers, null] as $number) {
            if ($number !== $previous + 1) {
                $runs[] = $start === $previous ? (string) $start : "{$start}-{$previous}";
                $start = $number;
            }

            $previous = $number;
        }

        $out[] = $word.' '.implode(', ', $runs);
    }

    return implode('; ', $out);
};

$controls = $groups['control'];
unset($groups['control']);
$written = $refused = $changed = 0;

fwrite(STDOUT, trim($versionOutput[0])."\n");

foreach ($groups as $group => $result) {
    $written += $result['written'];
    $refused += count($result['refused']);
    $changed += count($result['changed']);

    fwrite(STDOUT, sprintf(
        "%-52s %3d written, %2d changed%s%s\n",
        $group,
        $result['written'],
        count($result['changed']),
        $result['changed'] === [] ? '' : ' ('.$ranges(array_column($result['changed'], 0)).')',
        $result['refused'] === [] ? '' : '; refused '.$ranges($result['refused']),
    ));
}

$blind = $controls['written'] - count($controls['changed']);
$modulesAgree = $modulesAfter === $ordered;

fwrite(STDOUT, sprintf(
    "rust layout: %d layouts written, %d changed by rustfmt; %d shapes refused; %d of %d controls changed; module order %s\n",
    $written,
    $changed,
    $refused,
    count($controls['changed']),
    $controls['written'],
    $modulesAgree ? 'agrees' : 'differs',
));

if (! $modulesAgree) {
    fwrite(STDOUT, "--- module order, written\n{$ordered}--- rustfmt\n{$modulesAfter}");
}

$shown = 0;

foreach ($groups as $group => $result) {
    if ($only !== null && ! str_contains($group, $only)) {
        continue;
    }

    foreach ($result['changed'] as [$label, $before, $after]) {
        if ($shown++ >= $show) {
            break 2;
        }

        fwrite(STDOUT, "--- {$group}, {$label}: written\n{$before}\n--- rustfmt\n{$after}\n");
    }
}

exit($changed === 0 && $blind === 0 && $modulesAgree ? 0 : 1);
