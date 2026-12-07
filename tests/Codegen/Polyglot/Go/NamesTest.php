<?php

namespace Splicewire\Beam\Tests\Codegen\Polyglot\Go;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Splicewire\Beam\Codegen\Polyglot\Go\Names;
use Splicewire\Beam\Codegen\Polyglot\Go\Unemittable;
use Splicewire\Beam\Codegen\Polyglot\Go\UnemittableReason;

/**
 * The Go identifier for each kind of name: how a name is split into words, and what happens to a word Go keeps.
 */
final class NamesTest extends TestCase
{
    #[DataProvider('names')]
    public function test_a_name_becomes_its_identifier(string $kind, string $name, string $identifier): void
    {
        $this->assertSame($identifier, Names::{$kind}($name));
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function names(): array
    {
        return [
            // Words are split at anything that is not an ASCII letter or digit, and where the case turns.
            ['exported', 'GuestTokens', 'GuestTokens'],
            ['exported', 'guest_tokens', 'GuestTokens'],
            ['exported', 'guest-tokens', 'GuestTokens'],
            ['exported', 'guest tokens', 'GuestTokens'],
            ['exported', 'guestTokens', 'GuestTokens'],
            ['exported', 'HTMLBody', 'HtmlBody'],
            ['exported', 'OAuth2Clients', 'OAuth2Clients'],
            ['exported', 'page2Size', 'Page2Size'],
            ['exported', 'naïve', 'NaVe'],

            // A word in the table of initialisms is written in capitals wherever it stands. A plural is another word.
            ['exported', 'thing_id', 'ThingID'],
            ['exported', 'userUuid', 'UserUUID'],
            ['exported', 'api_url', 'APIURL'],
            ['exported', 'v2API', 'V2API'],
            ['exported', 'http_json_uri', 'HTTPJSONURI'],
            ['exported', 'ids', 'Ids'],
            ['exported', 'identity', 'Identity'],

            // An identifier does not begin with a digit.
            ['exported', '2fa', 'N2fa'],
            ['positional', '2fa', 'n2fa'],

            // A service, and the file it is written to.
            ['service', 'Things', 'ThingsService'],
            ['service', 'guest_tokens', 'GuestTokensService'],
            ['file', 'Things', 'things_service.go'],
            ['file', 'GuestTokens', 'guest_tokens_service.go'],
            ['file', 'OAuth2Clients', 'o_auth2_clients_service.go'],
            ['file', 'APIKeys', 'api_keys_service.go'],
            ['file', '2fa', '2fa_service.go'],

            // The ending is what Go reads a file name by, so a domain cannot make a test file or one for another system.
            ['file', 'Test', 'test_service.go'],
            ['file', 'Linux', 'linux_service.go'],
            ['file', 'windows_amd64', 'windows_amd64_service.go'],

            // A method. `Xml` is not an initialism, so no method is the `MarshalXML` that `go vet` checks.
            ['method', 'list', 'List'],
            ['method', 'getHTML5Page', 'GetHtml5Page'],
            ['method', 'find_by_id', 'FindByID'],
            ['method', 'marshalXML', 'MarshalXml'],
            ['method', 'error', 'Error'],
            ['method', 'do', 'Do'],

            // A field of a record takes a mark when a generated record can have a method of its name.
            ['field', 'created_at', 'CreatedAt'],
            ['field', 'error', 'Error_'],
            ['field', 'Error', 'Error_'],
            ['field', 'marshal_json', 'MarshalJSON_'],
            ['field', 'marshalJson', 'MarshalJSON_'],
            ['field', 'errors', 'Errors'],
            ['field', 'unmarshal_json', 'UnmarshalJSON'],

            // A positional argument begins small, and its later words are written as anywhere else.
            ['positional', 'thingId', 'thingID'],
            ['positional', 'thing_id', 'thingID'],
            ['positional', 'ID', 'id'],
            ['positional', 'URL', 'url'],
            ['positional', 'api_key', 'apiKey'],
            ['positional', 'Name', 'name'],

            // One that is a keyword, a predeclared identifier, a local of the generated method or an imported package
            // takes a mark.
            ['positional', 'type', 'type_'],
            ['positional', 'Type', 'type_'],
            ['positional', 'range', 'range_'],
            ['positional', 'string', 'string_'],
            ['positional', 'len', 'len_'],
            ['positional', 'nil', 'nil_'],
            ['positional', 'ctx', 'ctx_'],
            ['positional', 'input', 'input_'],
            ['positional', 'request', 'request_'],
            ['positional', 's', 's_'],
            ['positional', 'json', 'json_'],
            ['positional', 'JSON', 'json_'],
            ['positional', 'runtime', 'runtime_'],
            ['positional', 'context', 'context_'],
            ['positional', 'types', 'types'],
            ['positional', 'requestId', 'requestID'],
        ];
    }

    /**
     * A request's name is its own only within its domain, and Go has one package, so both are in the identifier.
     */
    public function test_a_request_is_named_for_its_domain(): void
    {
        $this->assertSame('ThingsCreateThingInput', Names::input('Things', 'CreateThing'));
        $this->assertSame('ThingsCreateThingRequest', Names::builder('Things', 'CreateThing'));
        $this->assertSame('GuestTokensMintGuestTokenInput', Names::input('guest_tokens', 'mint-guest-token'));
        $this->assertSame('APIKeysGetAPIKeyRequest', Names::builder('ApiKeys', 'GetApiKey'));
        $this->assertSame('N2faListCodeRequest', Names::builder('2fa', 'ListCode'));
    }

    #[DataProvider('constants')]
    public function test_a_case_becomes_a_constant_named_for_its_enum(int|string $case, string $constant): void
    {
        $this->assertSame($constant, Names::constant('Kind', $case));
    }

    /**
     * @return list<array{0: int|string, 1: string}>
     */
    public static function constants(): array
    {
        return [
            ['a', 'KindA'],
            ['two_stem', 'KindTwoStem'],
            ['dark-blue', 'KindDarkBlue'],
            ['id', 'KindID'],
            ['ID', 'KindID'],

            // The enum's name is in front, so a digit needs no mark, and a negative number is named for its digits.
            ['15x', 'Kind15x'],
            [0, 'Kind0'],
            [25, 'Kind25'],
            [-5, 'Kind5'],
        ];
    }

    #[DataProvider('unnamed')]
    public function test_a_name_with_no_letter_or_digit_is_refused(string $kind): void
    {
        try {
            Names::{$kind}('— ·', 'somewhere');
        } catch (Unemittable $refused) {
            $this->assertSame(UnemittableReason::EmptyName, $refused->reason);
            $this->assertSame('somewhere', $refused->where);
            $this->assertStringContainsString('[— ·]', $refused->getMessage());

            return;
        }

        $this->fail("A name with no letter or digit was written as a {$kind}.");
    }

    /**
     * @return list<array{0: string}>
     */
    public static function unnamed(): array
    {
        return [['exported'], ['service'], ['method'], ['field'], ['positional'], ['file']];
    }

    /**
     * Left out, the part with no word would give two items one name.
     */
    #[DataProvider('parts')]
    public function test_a_part_with_no_letter_or_digit_is_refused(string $kind, string $first, string $second): void
    {
        try {
            Names::{$kind}($first, $second, 'somewhere');
        } catch (Unemittable $refused) {
            $this->assertSame(UnemittableReason::EmptyName, $refused->reason);
            $this->assertSame('somewhere', $refused->where);
            $this->assertStringContainsString('[—]', $refused->getMessage());

            return;
        }

        $this->fail("A part with no letter or digit was left out of a {$kind}.");
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function parts(): array
    {
        return [['input', '—', 'CreateThing'], ['input', 'Things', '—'], ['builder', '—', 'CreateThing'], ['builder', 'Things', '—'], ['constant', 'Kind', '—']];
    }

    #[DataProvider('vetted')]
    public function test_a_method_go_vet_holds_to_a_standard_signature_is_refused(string $name, string $method): void
    {
        try {
            Names::method($name, 'somewhere');
        } catch (Unemittable $refused) {
            $this->assertSame(UnemittableReason::ReservedName, $refused->reason);
            $this->assertSame('somewhere', $refused->where);
            $this->assertStringContainsString("[{$name}]", $refused->getMessage());
            $this->assertStringContainsString("[{$method}]", $refused->getMessage());

            return;
        }

        $this->fail("The method {$method} was written.");
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function vetted(): array
    {
        return [
            ['gobDecode', 'GobDecode'],
            ['gob_encode', 'GobEncode'],
            ['marshalJSON', 'MarshalJSON'],
            ['marshal_json', 'MarshalJSON'],
            ['readByte', 'ReadByte'],
            ['read_rune', 'ReadRune'],
            ['unmarshalJson', 'UnmarshalJSON'],
            ['unreadByte', 'UnreadByte'],
            ['unread-rune', 'UnreadRune'],
            ['WriteByte', 'WriteByte'],
        ];
    }

    /**
     * The words Go keeps: its keywords and the identifiers it declares before any file does.
     */
    public function test_every_word_go_keeps_takes_a_mark_as_a_positional_argument(): void
    {
        $keywords = [
            'break', 'case', 'chan', 'const', 'continue', 'default', 'defer', 'else', 'fallthrough', 'for', 'func', 'go',
            'goto', 'if', 'import', 'interface', 'map', 'package', 'range', 'return', 'select', 'struct', 'switch', 'type',
            'var',
        ];
        $predeclared = [
            'any', 'bool', 'byte', 'comparable', 'complex64', 'complex128', 'error', 'float32', 'float64', 'int', 'int8',
            'int16', 'int32', 'int64', 'rune', 'string', 'uint', 'uint8', 'uint16', 'uint32', 'uint64', 'uintptr', 'true',
            'false', 'iota', 'nil', 'append', 'cap', 'clear', 'close', 'complex', 'copy', 'delete', 'imag', 'len', 'make',
            'max', 'min', 'new', 'panic', 'print', 'println', 'real', 'recover',
        ];

        $this->assertCount(25, $keywords, 'the keywords of Go');

        foreach ([...$keywords, ...$predeclared] as $word) {
            $this->assertSame($word.'_', Names::positional($word), $word);
        }
    }
}
