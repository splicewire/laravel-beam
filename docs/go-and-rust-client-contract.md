# The Go and Rust client contract

> Owner: `splicewire/laravel-beam`. Decided by
> [ADR-0248](adr/0248-go-and-rust-clients-are-emitted-by-beam-and-held-to-the-php-client-by-a-wire-corpus.md).
> This is contract version 1. The emitters under `src/Codegen/Polyglot/`, the runtimes in `splicewire/go-connector` and
> `splicewire/rust-connector`, and the wire corpus are all built to it.

Two rules decide every question this document leaves open:

- **The PHP client is the oracle.** For the same arguments, a Go or Rust request equals the PHP request on method,
  path, query, body and auth header, apart from the differences section 10 lists. The wire corpus holds that for
  every case it records, and section 9 says what its values keep clear of. Where this document and the wire corpus
  disagree, the corpus is right and this document is corrected in the same change.
- **Generation refuses rather than guesses.** A name collision, an operation the registry lists but the spec lacks, or
  a shape this document does not cover stops generation with a message naming what was being written and one of the
  reasons section 12 lists. Nothing is renamed silently. One thing is left out without stopping, because PHP leaves it
  out: a query parameter the PHP request has no argument for. Each is listed on its request and counted in the
  manifest (section 3).

## 1. Inputs

Both stacks read the same two inputs the PHP stack reads.

| Input | Source | Used for |
| --- | --- | --- |
| The model | `CodegenModel` from the host's OpenAPI model source, wrapped by a source that adds `meta` keys for the new stacks only | operations, records, enums |
| The options | derived by the host at boot from `codegen.options.splicewire-client` | `domains`, `requests`, the keys of `data` |

The wrapping source adds these keys to each operation's `meta` and changes nothing else in the model. The PHP client
generated from the wrapped model is byte-identical to the one generated from the plain model.

| Key | Holds |
| --- | --- |
| `parameterLocations` | one `{name, in}` for each entry of `params`, in the same order. `in` is the OpenAPI location: `path`, `query`, `header` or `cookie` |
| `requestContent` | the request body's media types, in spec order. Empty when the operation has no body |
| `responseContent` | each status the spec declares, with its media types. Empty when the spec declares no response |
| `streamEvents` | the event names the operation's route declares as a stream, in declaration order. Empty when the route declares none. `null` when the host has no route for the operation, so nothing was read |
| `unnamedParameters` | present only when it is not zero: how many parameter entries of the spec the model does not carry |

The first three are read from the spec. `streamEvents` is read from the host's router with
`RouteReturnType::streamsFor()`, the reading beam's client manifest uses, because the spec does not show every stream
(section 11).

The source records and does not judge. The resolver refuses, and only for a registered operation: a `header` or
`cookie` parameter (section 3), an unnamed parameter, a request media type other than `application/json` and
`multipart/form-data` (the body kinds of section 2 cover no other), and a stream (section 11): a `streamEvents` that
is not an empty list, or a `text/event-stream` response.

A registered operation whose `meta` lacks one of the first four keys, or whose `parameterLocations` does not name each
entry of `params` at its position, did not come from the wrapping source. The resolver stops there, because it cannot
tell "none" from "not read". It also reads the keys the PHP generator reads: `multipart`, `multipartFile`,
`parameterDefaults` and `errors`.

From a `requests` hint the resolver reads `collapseBody`, `pathParams`, and under `resource`: `raw`, `typed`,
`parameters`, `bind`, `result` (`type`, `path` and `required`) and `variants`. `resource.parameters` and `bind` are
keyed by the PHP constructor name of an argument (`configField`, not `config`), as in PHP.

Three things are read only to learn a name PHP has already chosen, and no class they name is loaded:

- `resource.adapter` and the keys of the `data` option say whether PHP writes a typed method, which decides the
  method's name (section 3).
- The resource-level `body` hint says which arguments PHP gathers into a payload. PHP ignores `parameters` for those,
  so they keep their constructor names.

`typedAliases` adds no method. `collapseBody` on an operation with no body is ignored, as PHP ignores it. The options
`adapters`, `aliases`, `factories`, `errors` and `namespace` are not read. An `include` option stops generation: the
PHP stack replaced it with `domains`.

Each stack adds options of its own:

| Option | Stack | Default | Meaning |
| --- | --- | --- | --- |
| `module` | Go | `github.com/splicewire/go-connector` | the module path generated imports use |
| `crate` | Rust | `splicewire-connector` | the package name; the library name is the same with `_` for `-`. The generated modules reach the runtime as `crate::runtime` and do not carry the name. The conformance test (section 9) is compiled outside the crate, and is where the name is written |
| `methods` | both | `[]` | per `"VERB /path"` overrides of a registered operation: `name`, and `returns: raw`. Empty until a derived name or return is wrong |
| `deny` | both | `[]` | globs over that stack's own emitted paths. The resolver does not read it, and the PHP stack's globs are not carried over |

**The `methods` option.** `name` renames the operation's primary method and leaves its variants' names alone.
`returns: raw` makes every method of the operation that would return a record return the raw response; a `result`
hint is the host's own instruction and stands, and the declared refusals stay. An override stops generation when it
names an operation the registry does not list, holds a key other than `name` and `returns`, gives a name that is not
an identifier or a `returns` other than `raw`, or sets `returns: raw` where no method returns a record, so that it
would change nothing. The option is never given to the PHP generator. The parity comparison (section 2) is given it,
and does not compare a name or a return it overrides.

**The `deny` option.** A glob is matched against a generated path, written from the repository root. In Rust a glob that
matches `src/api/<module>.rs` leaves that domain out whole: its file, its `pub mod` line, its accessor on the client and
its function and test in the replay's table (section 8). In Go a glob that matches `api/<domain>_service.go` leaves that
domain out whole: its file, its field on the client, its line of `NewClient` and its entry in the replay's table.
Records and enums are not filtered, so a type only that domain reaches is still written. A glob that matches
`MANIFEST.json`, `src/api/mod.rs`, `src/api/types.rs`, `src/api/enums.rs` or `tests/conformance/table.rs` (in Go
`MANIFEST.json`, `api/client.go`, `api/types.go`, `api/enums.go` or `conformance/table_test.go`) stops generation: every
other generated file is written against the first four, and the table is the one file that calls every service. So does
an entry that is not a non-empty string (`denyGlob`, section 12). The Go emitter checks a domain's name and that it has
a method before it applies `deny`, so a domain a glob leaves out can still stop generation for either. The manifest's
file list follows `deny`. Its counts do not: they are the surface's.

**The `module` option.** A generated Go file that calls the runtime imports it as `<module>/runtime`. The option is
written nowhere else: the emitter does not write `go.mod`, whose `module` line has to say the same. The option has to
have the shape below, or generation stops (`modulePath`, section 12). The shape is narrower than what the `go` command
takes, so that the path is written into an import as it is: at most 255 characters; first a host name of lower-case
ASCII letters, digits and `-` with at least one `.` in it; then elements of ASCII letters, digits, `-`, `_` and `.`
joined by `/`, none of them empty and none beginning or ending with a `.`. A path that ends in `/v0` or `/v1`, or in a
version written with a zero in front (`/v02`), is refused as well: the first major version Go writes in a path is `/v2`.

## 2. The surface description

One resolver, `SurfaceResolver::resolve($model, $options)`, turns the inputs into a language-neutral description. Both
emitters and the corpus read only this. It writes no file and knows no language. Closed sets below are PHP backed
enums in the resolver.

```
Surface   { contract: 1, counts, services[], types[], enums[], refusals[] }
Service   { domain, requests[], methods[] }
Request   { key: "VERB /path", verb, path, name, pathArgs[], queryArgs[], body, dropped[] }
Body      { kind: none | json | collapsed | multipart, args[], members[], fileArg? }
Member    { wire, arg, echo? }
Arg       { name, wire, type, required, unset, location: path | query | queryFamily | body | part, facets[]?, doc? }
Dropped   { wire, reason: nameTaken | notAnIdentifier }
Method    { name, request, binds{argName: constant}, returns, refusals[], doc }
Returns   { kind: raw | record | recordList | json | string, type?, path?, required[]? }
Refusal   { status, type, required[] }
Type      { name, source, fields[], doc? }         a field is { name, type, doc? }
Enum      { name, source, backing: string | int, cases[] }
T         { kind, name?, boxed?, inner? }
```

- `Request.name` is the PHP request class name from `SdkNaming::classNameFor()`, the one piece of code the resolver
  shares with the PHP generator. `Method.request` is the request's `key`.
- `Arg.name` is the name a PHP caller writes on the primary method: the constructor parameter's name, or the name
  `resource.parameters` gives it. An argument the primary method binds, or one behind a resource-level `body` hint,
  keeps the constructor name. It is a lowerCamel identifier, and the corpus keys arguments by it (section 9).
- `Arg.wire` is the exact wire key and is never derived from `name`. The one argument of a collapsed body has no key,
  so its `wire` is empty. A family argument's `wire` is its prefix, and its `facets` are the keys the spec declares for
  it, sorted.
- `Arg.required` says the PHP constructor parameter has no default, and `Arg.unset` is that default: the JSON value the
  PHP client sends when the caller leaves the argument out (section 4). A path argument and the multipart file are
  always required. A query argument never is.
- `Arg.doc` is the spec's description where it has one. A family's lists its facets.
- `Body.args` are the arguments a caller passes. `Body.members` is what a JSON or multipart body holds, in the order
  PHP sends it: each member's wire key and the name of the argument that fills it. A member with `echo: true` is filled
  by a path argument and is not an argument of its own (section 4). A collapsed body has no members. `Body.fileArg`
  names the multipart argument that is the file.
- `Request.dropped` lists the query parameters no client sends (section 3).
- `T` is a neutral type. Its `kind` is one of `string`, `uuid`, `int`, `float`, `bool`, `timestamp`, `bytes`, `json`,
  `file`, `list`, `map`, `optional`, `record` and `enum`. A `list`, a `map` and an `optional` carry `inner`; a `record`
  and an `enum` carry the emitted `name`. `boxed: true` marks a reference that closes a cycle (section 5). `file` is
  the multipart file argument and nothing else.
- `Type.source` and `Enum.source` are the component's name in the spec, and `name` is the emitted name (section 3).
  An enum's `cases` are its values.
- `Method.refusals` are the refusals the operation declares: the status as a string, the emitted type, and the members
  a body must hold to be one (section 6). `Surface.refusals` names each refusal type once, in the order first declared.
- `Method.binds` is keyed by `Arg.name`. A request has one primary method and one more per `variants` entry.
- `counts` holds what the manifest records (section 8).

**Order.** Services are in registry order, and a service's requests and methods are in the order the registry lists
its operations. Types and enums are in model order. The PHP generator writes its resources, and each resource's
methods, in the model's order, so the comparison below pairs requests by key and does not require the two orders to
agree.

Measured on the fixture (`splicewire/splicewire-app` `5e765013a7`, 2026-12-06): 24 services, 96 requests, 101 methods,
87 record types, 14 enums and 1 refusal type. 93 fields of those records are untyped JSON at some depth, and 7 query
parameters are dropped.

**Parity.** `Parity\SurfaceParity::differences()` compares the description with the PHP client
`SplicewireClientGenerator` writes from the same model and options, and returns one line per difference. An empty list
is the proof. The PHP side is read out of the generated files by `Parity\PhpClientReader`, a parser that shares no code
with the generator, reads the code and never the options, and stops (`UnreadablePhpClient`) at a shape it does not
know rather than skipping it. The reader reads which property a request sends for each wire key and placeholder; the
comparison judges whether it is the right one. Four things are read whole, statement by statement, so that PHP which
sends something else cannot give the same facts: `defaultQuery()`, each part of a multipart body, the constructor
call of a raw method, and the call a typed method or an alias forwards with. A typed method or an alias forwards in
one form only, its own parameters, each once and in order, and the reader stops at any other.

Compared, both ways: the services and their request classes; for a request its verb, its path and the argument that
fills each placeholder, every constructor argument by position (name, required, value when unset, type), its body kind
and members in order, and its query parameters and families; for each of its methods, in order, the name, the bound
arguments, how the result is read, and the refusals PHP dispatches; and every argument a method takes and passes on:
the raw method's own parameter and the typed method's in the same position (name, required, value when unset, type),
and for a member of the payload a resource-level `body` hint builds, whether it may be left out and what is sent when
it is.

Not compared, because the PHP client has no counterpart or does not carry it in its code:

- the record and enum types, and so the record a typed method returns (PHP reads responses through hand-written
  adapters);
- what the raw method PHP writes beside a typed one returns, and the names `typedAliases` adds (the reader holds an
  alias to the one form above and to the parameters of the method it names);
- a family's facets, and descriptions;
- what a method returns where PHP has no typed method, and the refusals of a method PHP gives no dispatch.

Both classes sit in `src/`, so a host runs the same comparison on a client it has just generated:
`SurfaceParity::differences(SurfaceResolver::resolve($model, $options), PhpClientReader::read($files), $options['methods'] ?? [])`.
This package's test reads the PHP client frozen beside the model in `tests/Codegen/Polyglot/Fixtures/flagship-sdk/`,
which the host's `sdk:capture-model` command generates from that model and those options. This package cannot
generate that client: the `data` and `adapters` options name classes only the host installs. On small constructed
models the tests run the real generator, which is where a hint changed on one side only is shown to fail.

## 3. Methods and arguments

**Method name.** PHP emits a raw method and, for most operations, a typed one. Go and Rust emit one method. Its neutral
name is the PHP typed method name where PHP emits a typed method, otherwise the PHP raw method name. PHP emits a typed
method when the hint has `result` or `adapter`, or when the host's `data` option has an entry for the component the
operation returns. So the name follows the host's `data` option: mapping one more component there renames that
operation's method in Go and Rust. The typed name is the hint's `typed`. Without one it is the raw name less a trailing
singular of the domain (`getComposition` is `get` in `Compositions`), or the raw name with `Typed` where it does not
end with one or is nothing but one. A `typed` or `typedAliases` hint on a method PHP has no typed method for stops generation. A `methods`
override replaces the primary method's name (section 1).

**Arguments.** They follow the PHP request constructor: path arguments in path order, then body arguments in the
body's field order, then query arguments in spec order, then one argument per bracketed query family. A parameter is a
path argument when the path interpolates `{name}` and a query argument otherwise, which is the PHP generator's rule.
The wrapping model source records each parameter's OpenAPI `in:` (`meta.parameterLocations`). Generation stops for a
`header` or `cookie` parameter, for an `in:` that disagrees with the path, for a placeholder no parameter is named for,
and for path parameters the spec lists in an order other than the path's. `pathParams` renames a path argument and
`resource.parameters` renames any argument, as they do in PHP. An entry of either, or of `bind`, that names no argument
stops generation, and so does a variant that names an argument differently from its primary method. A bracketed query
family (`filter[status]`, `filter[kind]`) is one argument named for the prefix.

**Argument types.** A path argument is a string, a uuid, an int or an enum. A query argument is one of those, a float
or a bool, or a list of them. A multipart part is any of those scalars, or a list of strings, numbers, enums or JSON
values. A JSON body argument is any type of section 5. Two shapes have no wire form to copy and stop generation: an
argument the model resolves to a scalar through a literal or an alias, which PHP types as an array; and a boolean
multipart part that may be left out, which the PHP client sends as a boolean and not as `1` or `0`, and which its HTTP
library refuses.

**Names PHP keeps.** The PHP generator keeps eight names for its HTTP library's request: `config`, `headers`, `query`,
`method`, `connector`, `middleware`, `response` and `body`. A JSON body member or a multipart part with one of them
takes the suffix `Field` in PHP (`config` is `configField`), and the surface names it the same way;
`resource.parameters` can give the caller's name back (`configField: config`). PHP renames nothing else, and it writes
every argument as a property of the request class. Generation stops (`reservedArgumentName`) where that property is
one the library's request declares itself, because there is then no working PHP request to match:

- `config`, `headers`, `query`, `method` or `response` as a path argument (after `pathParams`), a query argument, a
  query family or a `collapseBody` name;
- `body` in one of those positions, on a request that has a body;
- one of the ten properties the generator's list lacks, in any position, a body member and a multipart part included:
  `authenticator`, `mockClient`, `allowBaseUrlOverride`, `throwOnMaxTries`, `useExponentialBackoff`, `retryInterval`,
  `tries`, `middlewarePipeline`, `delay` and `macros`.

`connector` and `middleware` are not properties of the request, and neither is `body` on a request with no body. PHP
writes a working class for an argument with one of those names, and the surface describes it like any other.

Measured 2026-12-06 against `saloonphp/saloon` 4.5.2, the version the flagship installs. The PHP generator wrote a
request for each of the 18 names as a query parameter, a path parameter, a path parameter of a request with a JSON
body, and a JSON body member, and each class was loaded: 72 classes, of which 56 do not work and 16 do. Of the 56, 55
are a fatal error when the class is loaded, and one, the optional query parameter named `response`, loads and becomes
the class the library builds its response from. The resolver refuses those 56 and describes those 16. On the fixture
no argument is refused for its name: 0 of the 305 constructor parameters in the 102 request files of the frozen PHP
client have one of the 18, and of the surface's 303 arguments the one named with one of them is the body argument a
caller writes as `config` and PHP constructs as `configField` (`POST /splice/tower/grounding/coherence`).

The list is that version's. A property a later version of the library adds is not refused until it is added here.

**Parameters no client sends.** The PHP request has no argument for a query parameter whose camel-cased name is not an
identifier (`fields.name`, `2fa`) or is already the name of another argument (`per_page` beside `perPage`). PHP leaves
it out without a message. The surface leaves it out too, lists it under `Request.dropped` with the reason, and the
manifest counts them, so the omission is a number someone can read. On the fixture 7 list operations declare the page
size twice, as `perPage` and as `per_page`; those are its 7 dropped parameters.

**Signature.** Path arguments are positional. Every other argument is a field of one input value per request. Rust has
a module per domain and names it `<Request.name>Input`. Go has one `api` package, and a request class name is unique
only within a domain (`GenerateComposition` is a request of both Compositions and Studio), so Go names it
`<Domain><Request.name>Input`. The input is left out of the signature when the request has no body argument and no
query argument.

**The Rust signature.** A positional argument is `&str` for a string or a uuid, `i64` for an int and `&enums::X` for
an enum. The input follows the positional arguments and is passed by value. Its fields are the body arguments and then
the query arguments. An optional one is `Option<T>`, and the file of an upload is a `runtime::File`. An input with no
required field derives `Default`, so a caller writes the fields it sets and `..Default::default()`. An input with a
required field has no `Default`. It has `new(…)`, which takes the required fields in order and leaves the others
unset.

**The Go signature.** The first parameter of every method is a `context.Context`. A positional argument is `string` for
a string or a uuid, `int64` for an int and the enum's own type, by value, for an enum. The input follows the positional
arguments and is passed by value. Its fields are the body arguments and then the query arguments. A required one has its
type as it is, so one a caller does not set is sent as Go's zero value (`""`, `0`, `false`). An optional one is a
pointer, and `runtime.Ptr(value)` makes one from a constant. A list, a map and untyped JSON are never pointers: `nil` is
unset, and in a JSON body a required list or map that is `nil` is sent empty (`[]` or `{}`), never as `null`. The file
of an upload is a `runtime.File`. An input has no constructor: its zero value is every field unset. A method returns its
value and an `error`: a record by value, a list of records as a slice, untyped JSON as `json.RawMessage`, a string as
`string` and the raw response as `*runtime.Response`. With an error the value is the zero value of its type.

**Binds.** A method with `bind` sends the bound constant for that argument. A bound path argument is not a parameter
of the method. A bound argument of the input stays a field of it: left unset it takes the constant, and set to a
different value it makes the method return a configuration error before sending. A bound field that is required has
to be given, and has to hold the constant. The file of an upload cannot be bound.

**Constants.** A bound value has to be a value of its argument's type, and for an enum a case the enum declares. The
same holds for a default the spec declares for a query argument or a multipart part. An emitter stops where one is not
(`bindValue` and `argumentHasNoHelper`, section 12). A JSON body member is the exception: its unset value is sent as
the JSON the spec gives, whatever the member's type.

**Go constants.** The Go emitter writes a bound value or a declared default as a Go constant, so the value has to have
one that sends the same bytes: a string that is UTF-8, a whole number, a number with a fraction that is finite and is
not negative zero, a boolean, or a declared case of an enum, which is written as that case's constant. Anything else
stops generation as above. For a JSON body member the emitter writes a constant where the unset value is one of the
member's type and the value as JSON text where it is not, so negative zero is sent there as `-0.0`. An unset value JSON
has no form for (a number that is not finite, a string that is not UTF-8) stops generation there too
(`argumentHasNoHelper`).

**Uploads.** The file of a multipart request is one argument, which `resource.parameters` may rename. The PHP request
has a second parameter for the file's name (`fileName`); in Go and Rust the file value carries its own name, so a
rename of `fileName` is ignored, and a path or body argument with that name stops generation.

**Collisions.** Names are compared as Go and Rust will have them: letters and digits only, case ignored. Generation
stops for two requests of one domain with one class name (PHP writes one file over the other), two arguments of one
request, two methods of one service, two emitted types (records and enums together), two fields of one record, two
cases of one enum, and a Go input name that is an emitted type's name. The fix for a method is a `methods` override,
never an automatic suffix.

### Casing and keywords

| | Go | Rust |
| --- | --- | --- |
| Service | field `Fragments` of type `*FragmentsService` on the client | method `fragments()` returning `Fragments<'_>` |
| Method | `PascalCase` | `snake_case`, `async` |
| Type, enum | `PascalCase` | `PascalCase` |
| Field | `PascalCase` with a `json:"wire"` tag | `snake_case` with `#[serde(rename = "wire")]` on every field |
| Positional argument | `lowerCamel` | `snake_case` |
| Enum case | `<Enum><Case>` constant | `PascalCase` variant |

Go applies a closed initialism table when casing: `Id→ID`, `Url→URL`, `Uri→URI`, `Api→API`, `Uuid→UUID`, `Json→JSON`,
`Http→HTTP`. A Go positional argument that is a keyword or predeclared identifier takes a trailing underscore
(`type_`). A Rust identifier that is a keyword is written raw (`r#type`); `self`, `super` and `crate` cannot be raw and
take a trailing underscore.

**Rust names.** A name is split into words at every character that is not an ASCII letter or digit, before a capital
that follows a small letter or a digit, and before the last capital of a run that a small letter follows (`HTTPServer`
is `http_server` and `HttpServer`; `TX` is `Tx`). The emitter then settles what Rust itself would refuse with the
marks below, and stops (section 12) where it has no mark:

- An identifier that would begin with a digit takes a leading underscore. A name with no ASCII letter or digit stops
  generation (`emptyName`).
- A positional argument named `found`, `input`, `refusal`, `request` or `response` takes a trailing underscore,
  because the generated function uses those names itself. A field of an input is never renamed for this.
- An enum case that would be the variant `Unknown` or `Self` is `Unknown_` or `Self_`. `Unknown` is the variant that
  keeps a value the enum does not declare (section 5).
- A record, an enum, a service or an input that would be named `Box`, `Err`, `From`, `None`, `Ok`, `Option`, `Result`,
  `Self`, `Some`, `String` or `Vec` stops generation (`reservedName`). Every generated file uses those names for
  something else.
- A domain is a module and an accessor on the client. One whose module would be `enums`, `mod`, `runtime` or `types`
  stops generation (`moduleName`). So does one whose accessor would be `base_url`, `builder`, `clone`, `clone_from`,
  `fmt`, `guest` or `send`, which the runtime's client already has (`accessorName`), and one with no method
  (`emptyService`).
- Two items Rust would give one name stop generation (`nameTwice`): two domains, two records, two enums, two fields of
  a record, two variants of an enum, two methods of a service, two requests of a domain (by builder or by input), an
  input and its domain's service, two arguments of a request, and a path argument whose name is its own request's
  builder. The resolver has already refused most of these (section 3). The emitter checks them again because it
  compares the names as Rust spells them.

A request's builder (section 6) is a function of its domain's module, named for the request in `snake_case`:
`fragments::update_fragment`.

**Go names.** A name is split into words as a Rust name is, and a digit stays with the word before it. Each word is
capitalised, and a word of the initialism table is written in capitals: `mix_media_id` is `MixMediaID`, and
`stem_media_ids` is `StemMediaIds`, because `ids` is not in the table. Everything generated is one package, `api`, so
every type, constant and function shares one scope. The emitter settles what Go, `go vet` or that one scope would refuse
with the marks below, and stops (section 12) where it has no mark:

- An exported name that would begin with a digit takes a leading `N` (`2fa` is `N2fa`), and a positional argument a
  leading `n`. A name with no ASCII letter or digit stops generation (`emptyName`).
- A positional argument takes a trailing underscore when it is a Go keyword, a predeclared identifier (`string`, `len`,
  `nil`), a name the generated function uses itself (`ctx`, `err`, `found`, `input`, `request`, `response`, `s`) or a
  package the file imports (`context`, `json`, `runtime`). A field of an input is never renamed for this.
- A field of a record that would be `Error` or `MarshalJSON` is `Error_` or `MarshalJSON_`, in every record, because a
  record can have a method of either name (section 5).
- A method that would be `GobDecode`, `GobEncode`, `MarshalJSON`, `UnmarshalJSON`, `ReadByte`, `ReadRune`, `UnreadByte`,
  `UnreadRune` or `WriteByte` stops generation (`reservedName`): `go vet` holds a method of that name to the signature
  of a standard interface. `MarshalXML` and `UnmarshalXML` are on `go vet`'s list as well and cannot arise, because the
  casing writes that word `Xml`.
- Anything in the package that would be named `Client` or `NewClient` stops generation (`reservedName`), and so does a
  domain whose field on the client would be `Do`. The generated client has those three itself (section 8).
- A domain's service is `<Domain>Service`, and its file is the domain's words in lower case joined by `_`, then
  `_service.go` (`context_scopes_service.go`). The ending keeps the file from being a test file, from carrying a build
  constraint in its name (`_linux.go`) and from being one of the files every client has. A domain with no method stops
  generation (`emptyService`).
- A request's builder (section 6) is the function `<Domain><Request.name>Request`, named as the input is and for the
  same reason. An enum's case is the constant `<Enum><Case>`. A negative number is named for its digits: the case `-1`
  of `Kind` is `Kind1`.
- Two items Go would give one name stop generation (`nameTwice`): any two of the package's records, enums, constants,
  services, inputs and builders; two domains with one field on the client; two fields of a record or of an input; two
  methods of a service; and two path arguments of a request. The package's names are claimed in a fixed order (the
  records, the enums and their constants, then each domain's service with its requests' builders and inputs, in registry
  order), and the message names the one that came second and what already has the name. The resolver has already refused
  most of these (section 3). The emitter checks them again because it compares the names as Go spells them, and across
  the one package: `2fa` beside `n2fa`, or a record named `ThingsService` beside a domain named `Things`.

**Type names.** A type is named for its component's short name. The spec hash-suffixes some components
(`Name__<64 hex>`); the suffix is dropped. If any other component of the model has that short name, whether or not a
registered operation reaches it, the type keeps the first eight hex digits as `Name_<8 hex>`. The name is settled
against the whole model so that registering one more operation never renames an existing type. On the fixture 273 of
the model's 562 components carry the suffix, and no two hashes under one short name agree in their first eight digits.

## 4. The wire

| Part | Rule |
| --- | --- |
| URL | the base URL without a trailing `/`, then the path |
| Path argument | percent-encoded as one path segment. An empty value, `.` and `..` are a configuration error, because none of them is sent as one segment |
| Query argument | sent unless its value is null. Strings as written, integers in decimal, booleans as `1` and `0`, floats in the shortest form (`1.0` is `1`). A list is `key[0]=a&key[1]=b`. A family argument is a string-to-string map sent as `prefix[key]=value` |
| JSON body | every body argument is a member, always. An unset optional argument sends its `unset` value |
| Collapsed body | the one argument is the body, sent as given |
| Multipart body | the file argument is one part with a file name. A list is one part per element under the same name, and an unset or empty list adds no part. A null scalar is left out. A boolean is `1` or `0`. In a list of JSON values an element is written as it is when it is a string and in decimal when it is a whole number. Any other element (null, a boolean, a fraction, a list, an object) is a configuration error, because it has no one spelling in a part |
| No body | no body and no `Content-Type` |
| Headers | `Accept: application/json` always. `User-Agent` always: the client's name and its version (section 7). `Content-Type` comes from the body kind and is never set client-wide |
| Auth | bearer: `Authorization: Bearer <token>`. Guest: `X-Guest-Token: <token>`. Never both. A client with no token sends neither |

**The `unset` value** of an optional argument is, in order: the default the spec declares for it (`meta.parameterDefaults`,
which is `null` for an optional nullable property); otherwise `null` for a string, uuid, int, float, bool or enum;
otherwise `[]`. This is `SplicewireClientGenerator`'s rule, including its odd corner: an optional `timestamp` or `json`
argument with no declared default sends `[]`. The corpus work lists every argument that corner reaches, so it is a
measured number before anyone decides whether PHP should change. A declared default makes a body argument optional
whatever its type. A query argument is always optional, and a family argument is `[]` when unset. The PHP generator
would also read a default declared under a family's `prefix[]` key; the resolver does not, and the comparison would
report it. The fixture has none. An unset collapsed body is `[]`.

**A body member a path argument fills.** A body member whose PHP constructor name equals a path argument's is not an
argument: the body sends the path argument's value under the member's wire key, as PHP does. The test is on the
constructor name, after camel-casing and the `pathParams` rename, and not on the wire key. The surface marks the member
`echo`. A body argument sent under a wire key the path interpolates stops generation, because PHP would build the path
from the body argument.

Measured on `splicewire/laravel-connector` `bfe8a1c0f1`, 2026-12-06: `new UpdateFragment('id-1', name: 'x')` has the
body `{"id":"id-1","name":"x","slug":null,…}` with all 15 unset members present as `null`, and
`new ListFragment(page: 2, filter: ['status' => 'open'])` has the query `page=2&filter[status]=open` with the three
unset parameters absent.

## 5. Types

| Model | Go | Rust |
| --- | --- | --- |
| `string`, `uuid` | `string` | `String` |
| `int` | `int64` | `i64` |
| `float` | `float64` | `f64` |
| `bool` | `bool` | `bool` |
| `timestamp` | `string`, as sent | `String`, as sent |
| `bytes` | not written (below); a multipart file is `runtime.File` | not written (below); a multipart file is `runtime::File` |
| `json` | `any` as an input's own field, and in a list or a map there; `json.RawMessage` in a record and in a return | `serde_json::Value` |
| `list` of T | `[]T` | `Vec<T>` |
| `map` of T | `map[string]T` | `BTreeMap<String, T>` |
| `optional` T | `*T`; a list or map stays as it is and `nil` means unset | `Option<T>` |
| `ref` to a record | `T`; `*T` where the reference closes a cycle | `T`; `Box<T>` where the reference closes a cycle |
| `ref` to an enum | a named type over `string` or `int64` with one constant per case | an enum with one variant per case and `Unknown(String)` or `Unknown(i64)` |
| `literal` | the literal's primitive type | the literal's primitive type |
| `union`, `intersection`, `external`, an unnamed `record` | untyped JSON, as `json` above | untyped JSON, as `json` above |

- **Optional and nullable are one case.** The model has one `optional` kind for "may be left out" and "may be null".
  An input field of that kind is unset or set; section 4 says what unset sends. A response field of that kind decodes
  both a missing member and `null` to the unset value.
- **A record inside an argument leaves out its unset optional fields.** Section 4's "always a member" is about the
  arguments of the request. A record a caller passes as an argument, or inside one, is sent with the fields the caller
  set, as the array a PHP caller builds is. In Rust every optional field of a record carries
  `#[serde(skip_serializing_if = "Option::is_none")]`. So version 1 cannot send `null` for such a field (section 11).
- **`bytes` is not written.** The model's `bytes` is a string the spec marks as binary, and neither the spec nor the PHP
  client says how one is spelled inside JSON. A field or an argument of that type stops generation in the emitter
  (`typeHasNoRustForm` in Rust, `typeHasNoGoForm` in Go) until this document says. The fixture reaches none. The file of
  an upload is `file`, not `bytes`, and is the runtime's `File`; a `file` anywhere else stops generation the same way.
- **Rust records and enums.** A record derives `Clone`, `Debug`, `PartialEq`, `serde::Serialize` and
  `serde::Deserialize`. An enum derives `Clone`, `Debug`, `PartialEq`, `Eq` and `Hash`, has `as_str()` or `as_i64()`,
  and converts from `&str` or `i64`. An enum with no case, or with a case that is not a value of its backing type,
  stops generation (`enumCases`).
- **Go records and enums.** A record is a struct, and each field carries its wire key in a `json` tag, with `,omitempty`
  on an optional field. A wire key has to be one that every Go the client builds on reads the same way from a tag: ASCII
  letters, digits, spaces and punctuation other than a comma, a quote of either kind, a backtick and a backslash. Any
  other stops generation (`fieldKey`). Measured on go1.22.12 and go1.27.4, 2026-12-07: for a field tagged `json:"a'b"`
  the first sends the member under the Go field's name and the second leaves the member out. A letter outside ASCII is
  refused because each Go decides what a letter is with its own Unicode tables. Untyped JSON in a record is
  `json.RawMessage`, wherever the record travels. A record that holds a list or a map writes its own JSON
  (`MarshalJSON`, through `runtime.Encode`), because Go sends a `nil` list as `null` and `omitempty` leaves out an empty
  one: a required list or map that is `nil` is sent empty, and an optional one is left out only when it is `nil`. A
  record that is a refusal has `Error() string` on its pointer (section 6). An enum is a named `string` or `int64` with
  one typed constant per case. An enum with no case, with a case that is not a value of its backing type, with a string
  case that is not UTF-8, or backed by neither a string nor an int stops generation (`enumCases`).
- **Enums accept values they do not know.** A Go enum is a named string, so an unknown value passes through. The Rust
  emitter writes `Serialize` and `Deserialize` by hand so `Unknown` keeps the value it received.
- **What is emitted.** A record or an enum is emitted when a registered operation reaches it: through an argument, a
  record it returns, a declared refusal, or a field of a record already reached. A `result` hint and a raw return
  reach nothing. A reference to a component the model does not have stops generation.
- **Types are resolved once, in the surface.** A reference to an alias is the aliased type, and an alias that leads
  back to itself is `json`. An enum backed by anything but a string or an int is `json` and is not emitted. An
  optional of an optional is one optional.
- **Cycles.** The resolver, not each emitter, finds reference cycles among the reached records, so both languages
  break at the same field. It walks the records depth first in model order, each record's fields in order, and marks
  the field that leads back to a record still being walked (`boxed`). Only a direct or an optional reference is marked:
  one inside a list or a map needs no indirection.
- **Untyped fields are counted.** The manifest records how many fields fell back to untyped JSON at any depth
  (section 8). On the fixture that is 93 fields of the 87 emitted records.
- **Decoding** ignores members a type does not declare. A required member that is missing is the zero value in Go and
  a decode error in Rust; each language keeps its own convention.

## 6. Responses and errors

A method's return is resolved in this order:

1. A `result` hint: untyped JSON (or a string when the hint's type is `string`) taken at `result.path`, or the whole
   body when there is no path. When `result.required` names members, a value without them is a decode error. A type
   other than `array` and `string` stops generation, as it does in PHP. The hint's other keys are not read.
2. The model names a component under the `data` envelope, and it is a record or an alias of one: that type, or a list
   of it when the operation returns many. A `methods` override with `returns: raw` replaces this return and no other.
3. Otherwise the raw response: status, headers and body bytes. This includes a component that is not a record, such as
   an enum or an alias of a list.

A list method returns the items. It does not page: the caller passes `page` and `perPage` as in PHP.

**Reading a 2xx body** follows the PHP client. An empty body reads as an empty object, and a body that is not JSON is
a decode error.

| Return | Reads | When the value is not there |
| --- | --- | --- |
| A record | `data` | a missing or null `data` is read as an empty object, so a record with a required member is a decode error in Rust and zero values in Go |
| A list of records | `data` | a missing or null `data` is an empty list. A `data` that is anything but a list is a decode error (section 10) |
| Untyped JSON | the value at `result.path`, or the body | a list or an object comes back as it is. Anything else, a missing value included, comes back as an empty list |
| A string | the value at `result.path`, or the body | anything but a non-empty string is a decode error |

`result.path` is tried as one member name first and then as dotted segments, where a whole-number segment indexes a
list. A member that `result.required` names must hold a non-empty string, which is the check PHP makes.

Every method returns an error for a response outside 200 to 299. There are five kinds of error, the same in both
languages:

| Kind | When | Carries |
| --- | --- | --- |
| Configuration | the client or a request is set up wrongly (section 7 lists the cases). Nothing is sent | a message |
| Transport | the request did not complete | the cause |
| API | a status outside 200 to 299 with no declared refusal matching | status, headers, body bytes |
| Refusal | the operation declares a refusal for this status, the body is a JSON object holding every member that refusal requires, and the body decodes to the component | status, the decoded component and the response |
| Decode | a 2xx body that does not decode to the return type | the response |

A required member that is present and `null` counts as held, as `array_key_exists` does in PHP. A body that matches
no refusal declared for its status is the API error; a refusal is never a decode error.

One refusal type is emitted per declared component. A caller reaches it with `errors.As` in Go and
`Error::refusal::<T>()` in Rust. `errors.As` takes a target that is an error, so a generated Go refusal component has
an `Error() string` method on its pointer. `runtime.AsRefusal[T](err)` reaches a component with or without one. Every
method of an operation carries the refusals the operation declares (`meta.errors`), its variants and its raw-returning
methods included. The resolver applies the PHP generator's rule: a refusal whose required members are all generic
error keys (`success`, `message`, `errors`, `data`, `statusCode`, `meta`) stops generation. A refusal that names
anything but a record of the model stops it too. The PHP generator also requires a `data` entry for a refusal's
component; the resolver does not, because Go and Rust build the type from the spec.

Each request also has a public builder that returns the unsent request, so a caller who needs headers or pagination
members sends it through the runtime and reads the raw response. The builder takes every path argument and the input,
binds nothing, and registers the refusals the operation declares, which is how a request sent through the runtime gets
them (section 7). Every method of a request sends through that one builder. So two methods of one request that declare
different refusals stop generation (`refusalsDisagree`), and so does a refusal declared for anything but an HTTP status
from 100 to 599 (`refusalStatus`).

## 7. The runtime

The runtime is hand-written, small, and has no generated code in it.

| | Go (`runtime` package) | Rust (`runtime` module) |
| --- | --- | --- |
| Bearer client | `runtime.New(baseURL, runtime.WithToken(token))` | `Client::builder(base_url).token(token).build()` |
| Guest client | `runtime.NewGuest(tenantBaseURL, guestToken)` | `Client::guest(tenant_base_url, guest_token)` |
| Transport seam | `runtime.WithHTTPClient(doer)`, where `Doer` is `Do(*http.Request) (*http.Response, error)` | `.transport(t)`, where `Transport` takes a built `Request` and returns a `Response`; `.reqwest(client)` reuses a caller's client |
| Timeouts | total 180 s, connect 10 s; `WithTimeout` | the same defaults; `.timeout(d)` |
| Send | `Do(ctx, *Request) (*Response, error)` | `send(Request) -> Result<Response, Error>` |
| Cancellation | `context.Context` is the first argument of every method | dropping the future |

- A guest client refuses an empty token and refuses a bearer token. Its base URL is the tenant's own host.
- A client with no token is allowed and sends no auth header. A blank token is refused and is not read as none.
- **Send returns what a method returns.** A request carries the refusals its operation declares, so a request sent
  through the runtime gets the API or the refusal error for a response outside 200 to 299, and that error carries the
  response.
- **A configuration error** is returned before anything is sent for: a base URL that is not an absolute `http` or
  `https` URL, or that carries a user name, a password, a query string or a fragment; a blank token, or one that holds
  a control character; a guest client given a bearer token; a path argument that is empty, `.` or `..`; a path with a
  placeholder nothing filled, or a path argument given for a placeholder the path does not hold; an argument that
  cannot be written as JSON; a JSON value in a multipart part that is neither a string nor a whole number (section 4);
  a bound argument set to another value (section 3); and a timeout that is not longer than nothing. The base URL is
  used with surrounding space and trailing `/` removed. Go has four more: a method outside the five, a nil context
  and no request, which Rust's types rule out, and a path that cannot be written as a URL, which a generated path
  never is.
- **The first thing wrong with a request is the one reported.** A Rust helper that can fail returns a `Result`, and a
  generated method passes the error on with `?`. A Go helper that builds a request returns no error: the request keeps
  the first thing wrong with it, `Request.Err()` reads it and `Do` returns it before anything is sent, so a generated
  Go method is one call for each argument with no check between them.
- **Timeouts.** The client the runtime builds limits a whole request to 180 s and connecting to 10 s. A caller's own
  HTTP client (`WithHTTPClient(doer)`, `.reqwest(client)`) keeps its own limits; with `WithTimeout(d)` or
  `.timeout(d)` as well, that limit is put on each request. A custom Rust transport replaces the timeouts with
  whatever it does itself, so `.transport(t)` together with `.timeout(d)` or with `.reqwest(client)` is a
  configuration error. The defaults are public constants: `DefaultTimeout` and `DefaultConnectTimeout` in Go,
  `DEFAULT_TIMEOUT` and `DEFAULT_CONNECT_TIMEOUT` in Rust. The Go client puts its limit on the request's context and
  never on the HTTP client, so a request that outlives the limit fails with `context.DeadlineExceeded` as its cause
  on every Go version, as one whose context ran out of time does.
- **No redirect is followed** by the client the runtime builds. A response with a 3xx status comes back as it is and
  is the API error, with its `Location` header readable. Following one would send a guest token on to whatever host
  the redirect names, because an HTTP client drops `Authorization` on the way to another host and forwards any other
  header, and it would send a `POST` again as a `GET`. A caller's own HTTP client or transport keeps its own
  behaviour.
- TLS is verified by the client the runtime builds, and no setting turns that off. In Go that client has a
  transport of its own with every setting written out. It is not `http.DefaultTransport` and not a copy of it, which
  any package in the process can replace or tell to skip the check. A caller's own HTTP client or transport keeps its
  own settings.
- **The client names itself.** Every request the runtime builds carries `User-Agent`: the client's name, a `/` and its
  version, which is `splicewire-go-connector/<version>` in Go and `splicewire-rust-connector/<version>` in Rust. The
  value is a public constant, `runtime.UserAgent` in Go and `runtime::USER_AGENT` in Rust. The Go version is
  `runtime.Version`, kept by hand, and a release is tagged `v` and that number. The Rust version is the crate's. The
  header is set before the transport seam, so the `Recorder`, a caller's own HTTP client and a custom transport are
  all given it, and a package that sends through a framework's HTTP client sends it in place of the framework's own
  name. No setting changes it. The API names a sign-in token after the `User-Agent` of the request that asked for it.
  Without this rule a Go client's token is named for `net/http` and a Rust client's has no name. Section 9 does not
  compare the header.
- **A call is sent once.** The runtime sends each request one time and returns what happened. It does not send again
  after a transport error, a timeout or any status, `Retry-After` included, and it has no setting that would. A write
  sent twice is two writes, and the runtime cannot know that the first did not arrive; a caller that wants another
  attempt calls again. The rule is the runtime's. The HTTP library under it keeps its own handling of a connection:
  `net/http` and `reqwest` write a request again on another connection when the first could not have delivered it to
  the server (a kept-open connection the server had closed, an HTTP/2 stream the server refused), and `net/http` also
  a `GET` on a reused connection that got no byte of an answer. Neither writes again a `POST`, `PUT`, `PATCH` or
  `DELETE` the server may have received. A caller's own HTTP client or transport keeps its own behaviour, and a
  package that sends through a framework's HTTP client holds the framework to one attempt.
- **What an error and a client print.** An error's text is written by the runtime alone, so it can be logged. It
  never holds a token, a response body or a value read from one, a base URL that was refused or any part of one, or
  the text of another library's error: a transport's, a JSON decoder's or a URL parser's. Each of those can repeat
  what it was given, and a refused base URL may hold a key or a password the caller should not have put in it.
  - A base URL that does not parse is refused as `the base URL is not a URL`, and nothing more.
  - A request that did not complete says `the request did not complete` and, where the runtime can tell, one more
    thing from a closed list: `it timed out`, `the connection was not made` or, in Go, which has a context to cancel,
    `it was cancelled`.
  - A response that could not be read says one of four things: `the body is not JSON`, `data is not a list`,
    `<place> does not decode as <type>` or `the response requires a non-empty string at <place>`. The place is
    `the body`, `data`, `data[3]` or the path of a member, and the type is the one the method returns. The value
    that was found there is never said.
  - What is left out stays reachable in code, and printing it is the caller's choice: the cause of a transport error
    (`errors.Is`, `errors.As` and `Unwrap` in Go, `source()` in Rust), and the response of an API error, a refusal or
    a decode error.
  - The rule holds however an error is printed: in Go by the verbs that print an error's text or its Go syntax
    (`%v`, `%+v`, `%s`, `%q`, `%x`, `%X` and `%#v`), and in Rust by `Debug` as well as `Display`, because `unwrap`
    and `expect` print `Debug`.
  - An error about an argument the caller passed, such as one that cannot be written as JSON, may say what the
    encoder said. It describes what the caller gave, not what a server or the network answered.

  A client that is printed or formatted shows its base URL and which kind of token it has, never the token.
- **A recording transport is part of the runtime** (`Recorder` in both languages). It keeps each request it is given
  and answers from a list of canned responses, and with `200` and `{}` once the list is empty. The runtime's own
  tests, the generated conformance tests (section 9) and a caller's tests use the same one, and none of them opens a
  connection to anything but the local machine.
- The Rust request holds its body as a value (`None`, `Json`, `Multipart(parts)`), and the default transport encodes
  it. The Go request is a `*http.Request` by the time it reaches the seam: the Go runtime encodes a multipart body
  itself, under a boundary that occurs in no part (`splicewire-boundary-0000`, counting up until one is free), so one
  request is the same bytes every time it is built.
- **What generated Rust calls.** A generated statement is one call whose arguments are a name, a literal or a field of
  the input, so the runtime has a helper for each way an argument is sent. The helpers are public. Generated code is
  written against their names and against what each sends, so changing either is a change to this document and a
  regeneration.

  | For | Helpers |
  | --- | --- |
  | The request | `Request::new(method, "/path/{name}")`: the path is written with its placeholders. The methods are `GET`, `POST`, `PUT`, `PATCH` and `DELETE`, and any other stops generation (`verb`) |
  | A path argument | `path_arg(name, value)` for each placeholder, which percent-encodes the value |
  | A query argument | `query`, `query_opt`, `query_or`; `query_list`, `query_list_opt`; `query_family`, `query_family_opt` |
  | A JSON body member | `member`, `member_or`, `member_or_json`. A JSON body with no member stops generation (`emptyJsonBody`) |
  | A collapsed body | `payload`, `payload_or_json` |
  | A multipart part | `file`; `part`, `part_opt`, `part_or`; `part_list`, `part_list_opt`; `part_values`, `part_values_opt` |
  | A bound argument | `runtime::bind` for an optional field of the input and `runtime::bind_required` for a required one |
  | A refusal | `Refusal::of::<T>(status, &[])`, `requires(member)` for each required member, then `Request::refusal` |
  | A return | `Response::data` for a record and `data_list` for a list of records; `find` or `find_at(path)` for a `result` hint, then `Found::requires(member)` and `json` or `string` |

  The plain form sends a value that is always given. `_opt` sends nothing when the value is unset. `_or` sends the
  default the API declares, and `_or_json` an unset value written as JSON text (`[]`). An argument with no helper for
  its type, or for its unset value, where it travels stops generation (`argumentHasNoHelper`).
- **What generated Go calls.** The Go helpers send what the Rust helpers of the same row send. A helper that takes a
  scalar of the input (a string, a whole number, a number with a fraction or a boolean) is a generic function whose
  first argument is the request, because a Go method cannot have a type parameter of its own. The rest are methods of
  the request. An optional field of a Go input is a pointer, and `nil` is unset.

  | For | Helpers |
  | --- | --- |
  | The request | `runtime.NewRequest(method, "/path/{name}")` with `runtime.MethodGet`, `MethodPost`, `MethodPut`, `MethodPatch` or `MethodDelete` |
  | A path argument | `runtime.PathArg(request, name, value)` for each placeholder, which percent-encodes the value |
  | A query argument | `runtime.Query`, `QueryOpt`, `QueryOr`, `QueryList`; `request.QueryFamily`. A list or a family that is `nil` or empty sends nothing |
  | A JSON body member | `request.Member`, `MemberOr`, `MemberOrJSON` |
  | A collapsed body | `request.Payload`, `PayloadOrJSON` |
  | A multipart part | `request.File`; `runtime.Part`, `PartOpt`, `PartOr`, `PartList`; `request.PartValues` |
  | A bound argument | `runtime.Bind` for an optional field of the input and `runtime.BindRequired` for a required one. Each returns the configuration error, which the method returns before it builds a request |
  | A refusal | `runtime.RefusalOf[T](status, members...)`, then `request.Refusal` |
  | A return | `runtime.Data[T](response)` for a record and `runtime.DataList[T]` for a list of records; `response.Find()` or `FindAt(path)` for a `result` hint, then `Found.Requires(member)` and `JSON()` or `Text()` |
  | A record that writes its own JSON | `runtime.Encode(value)` (section 5) |

  `Opt`, `Or` and `OrJSON` are what `_opt`, `_or` and `_or_json` are above. Go has no `Opt` form for a list, a family or
  a list of parts, because `nil` is already unset there. A required list or map of a JSON body is sent with
  `MemberOrJSON` or `PayloadOrJSON`, so one that is `nil` is sent as `[]` or `{}`. `runtime.Encode` writes `<`, `>` and
  `&` as they are, where Go's own encoder writes an escape for each, so a record inside a body is the same bytes as any
  other member. `runtime.Ptr(value)` is for a caller, and no generated code calls it: an optional field is a pointer,
  and Go before 1.26 has no expression for a pointer to a constant. An argument with no helper stops generation as it
  does in Rust (`argumentHasNoHelper`).
- Dependencies: Go uses the standard library only. Rust uses `reqwest`, `serde` and `serde_json`. Neither depends on
  Laravel Go or Laravel Rust. Each client's minimum toolchain is whatever its own dependencies need. The Rust crate's
  is Rust 1.85, the highest its dependencies declare. The Go module has no dependency, so its own code sets the
  floor: Go 1.22, the `go` line of `go.mod` and the oldest Go its tests are run on. Generated Go has to build there
  too.

## 8. Repository layout

`D` marks a directory the emitter owns: every file in it is generated, and a file there that the manifest does not
list is an orphan. `G` marks one generated file in a directory that is otherwise written by hand. `R` marks the wire
corpus (section 9), which the recording command writes: no emitter writes it and no manifest lists it.

```
splicewire/go-connector                      splicewire/rust-connector
  go.mod                                       Cargo.toml
  splicewire.go      package splicewire        src/lib.rs
  runtime/           hand-written              src/runtime/          hand-written
  api/            D  services, inputs,         src/api/           D  one module per domain,
                     types, enums, refusals                          types, enums, refusals
  conformance/                                 conformance/
    cases/        R  <Domain>.json               cases/           R  <Domain>.json
    table_test.go G  how each method is called tests/conformance/
    replay_test.go   hand-written                table.rs         G  how each method is called
  example_test.go    hand-written                main.rs, replay.rs  hand-written
  examples/          hand-written              examples/             hand-written
```

Both replays read the same files of the corpus at the same path. Each has one generated file, the table, beside a
harness written by hand.

Each repository's `examples/` holds programs written against the services it commits. One program in each calls a
server, `live_proof.rs` in the Rust repository and `liveproof/main.go` in the Go one: it is run by hand against a fresh
install and never by a test. `composer polyglot:rust-client` and `composer polyglot:go-client` compile the programs for
the committed model and leave them out of the copy for any other model, because they name services only the committed
model has.

The Go repository's `example_test.go`, at its root, holds the examples `go doc` shows for the package. They are written
against the services the repository commits, and `go test` runs them through the runtime's recorder.
`composer polyglot:go-client` compiles and runs the file for the committed model and leaves it out of the copy for any
other model, for the same reason.

`splicewire.go` and `src/lib.rs` are hand-written and thin: they join the runtime and the generated code so a caller
builds one client. In Go, `splicewire.New(baseURL, opts...)` returns the generated `*api.Client`, and
`splicewire.NewGuest(tenantBaseURL, guestToken, opts...)` returns one for a guest. Both hand the runtime's client to
`api.NewClient`, and neither names a service, so the file is the same for every model.

**Manifest.** Each stack writes `MANIFEST.json` at the repository root. It holds the stack id, the contract version,
the surface's `counts` (services, requests, methods, types, enums, refusals, untyped fields and dropped parameters),
and the sorted list of every generated path: the files of the directories the emitter owns and each file marked `G`.
It does not list itself, and it does not list the corpus. It holds no timestamp and no commit id, so two runs over the
same inputs are byte-identical. The counts are the surface's whatever `deny` leaves out (section 1).

**Header.** Every generated Go file begins `// Code generated by splicewire-client-go. DO NOT EDIT.` Every generated
Rust file begins `// @generated by splicewire-client-rust. Do not edit.`

**Bytes.** The emitter's output is what is committed. `gofmt -l` printing nothing and `cargo fmt --check` passing are
part of each repository's toolchain proof.

**The Rust files.** `src/api/mod.rs` declares the modules in byte order and adds one accessor per domain to the
runtime's `Client`, in registry order. `types.rs` holds every record and `enums.rs` every enum. Each domain has one
file named for its module, holding the service with its methods and then, for each request, its input and its
builder. A generated file reaches the runtime as `crate::runtime` and its siblings as `super::types` and
`super::enums`. `src/lib.rs` declares `pub mod api;`.

**The Go files.** Everything generated but the replay's table is one package, `api`. `client.go` carries the package
comment and holds `Client`, which has one field per domain in registry order; `NewClient(*runtime.Client)`; and
`Client.Do`, which sends a request a builder returned and gives back the response as it came. `types.go` holds every
record and `enums.go` every enum with its constants. Each domain has one file, `<domain>_service.go` (section 3),
holding the service with its methods in registry order and then, for each request, its input and its builder. A file's
imports are one block: the standard library's packages in byte order, a blank line, then the runtime as
`<module>/runtime` (section 1).

**The Rust replay.** `tests/conformance/` is one test target. `table.rs` is generated. It has one function for each
domain, named for the domain's module, which calls the method a case names with the case's arguments, each read by
its `Arg.name`. It has one test for each domain, which hands that function to the harness. It holds no value of any
case, so recording the corpus again changes no generated file. An argument a method binds is not read from a case: an
optional one is passed as `None`, and a required one as the value the method binds it to. The table is compiled
outside the crate, so it names the library by the `crate` option (section 1). `main.rs` and `replay.rs` are written by
hand. Reading the corpus, building the client a case's `auth` asks for and comparing what was sent (section 9) are
there, so a change to the comparison is one change and never a regeneration.

**The Go replay.** `conformance/` is a package of its own, `conformance`, that holds test files and nothing else.
`table_test.go` is generated and declares one name, `table`. It has one entry for each domain, under the name the corpus
gives the domain, which calls the method a case names with the case's arguments, each read by its `Arg.name`, and fails
the case for a method the service does not have. It holds no value of any case, so recording the corpus again changes no
generated file. A path argument is read as its Go type where the method takes it. A field of the input is read as
required, as optional or as the request's file. An argument a method binds is not read from a case: a bound path
argument is not a parameter, a bound optional field is left unset, and a bound required field is set to the value the
method binds it to, the one value the method takes there. The table imports the generated package as `<module>/api`
(section 1), and only when an entry names it. `replay_test.go` is written by hand, for the module this repository is.
Reading the corpus, building the client a case's `auth` asks for and comparing what was sent (section 9) are there. It
compares the bytes the runtime's `Recorder` kept: the query as the URL carries it, a JSON body decoded, a multipart body
read part by part. `TestReplay` has one subtest for each file of the corpus and under it one for each case, so a failure
is named for its case. It fails for a file of a domain the client does not have, for a service with no file, and when
there is no file at all. Go's `encoding/json` matches a key in any letter case and reads a missing one as a zero value,
so the harness reads each object of a file itself: a key section 9 does not name, a key in other capitals and a key left
out each refuse the file. Go has nothing like Rust's struct literal, which does not compile with a field left out, so a
field the table never set is found two other ways: the harness fails a case that gives an argument the table did not
read, and the emitter's own test holds that every argument a caller can give is read once. `go build` leaves a test file
out, so the table is compiled by `go vet` and by `go test`, never by the build.

**No formatter runs on the Rust files.** The emitter lays out every line itself, from rules measured against
`rustfmt` at the crate's edition (2024) with no `rustfmt.toml`, and marks nothing `#[rustfmt::skip]`. A line it has
no measured rule for stops generation (`layout`): a host whose names are longer than the measured widths gets a
refusal that names the line, never a file `cargo fmt --check` would fail. `composer polyglot:rust-layout` proves the
rules against the installed `rustfmt`.

**Generated docs.** A method carries the operation's description, then ``Sends `VERB /path`.``, then one
``Fixes `name` to `value`.`` for each argument it binds. An input's field carries the argument's description (a
family's lists its facets) and ``Sent as `value` when unset.`` where an unset field sends something. A record and its
fields carry the component's descriptions, and an enum's variant carries the value it stands for. A description is the
spec author's text and `rustdoc` reads Markdown, so the emitter carries it over made safe, and `cargo doc` with
warnings denied is part of the proof:

- Outside a code span `\`, `[`, `]` and `<` are escaped, so nothing in the text becomes a link or an HTML tag. A
  Markdown link to an `http` or `https` URL and a `<https://…>` link are kept.
- A bare `http` or `https` URL is wrapped as `<…>`. Sentence punctuation after it, and a closing parenthesis it does
  not open, are not part of it.
- A backtick with no partner is escaped. A tab becomes four columns, and a line's indent is cut to three columns so it
  is never an indented code block.
- Every code fence is marked `text`, and one left open is closed, so no description is compiled as a doctest. That
  holds inside a block quote and a list item too: a fence that opens after a `>` or a list marker is written at the
  margin, its lines lose the markers it opened after, and it ends where its container does. The text after a marker
  keeps four columns of indent at most, because a fifth would start a code block there.
- A description's line keeps its own length. It is the one kind of generated line that is not held to the line width.

**Clippy.** The generated code passes `cargo clippy --all-targets -- -D warnings` with these allowed, and nothing
else:

| Where | Allowed | Because |
| --- | --- | --- |
| `src/api/mod.rs`, for the module | `doc_lazy_continuation`, `doc_overindented_list_items` | how a description's lists are indented is its author's Markdown |
| every generated `impl` of methods | `should_implement_trait`, `wrong_self_convention`, `new_ret_no_self` | a method is named for the API's operation, which may be `new`, `default`, `from_…` or `into_…` |
| a method, a builder or a `new` with more than seven parameters | `too_many_arguments` | the parameters are the API's arguments |
| `src/api/enums.rs` | `enum_variant_names` | the variants are the API's values |

**The Rust proof.** `composer polyglot:rust-client -- <crate dir>` writes the emitter's files into a copy of the
crate, exactly as written, and runs `cargo fmt --check`, Clippy as above, `cargo build`, `cargo test` and `cargo doc`
with warnings denied. For a model that has a corpus it puts the corpus beside them, and the replay has to run one
test for each file of the corpus and replay as many cases as the corpus holds. Controls show the checks can fail: a
generated line indented one column too far has to fail the format check, and an unused function added to
`src/api/mod.rs` has to fail Clippy. For every model `cargo test --doc -- --list` has `rustdoc` name each doc test it
finds, and none may be in `src/api/`; a doc comment with a Rust fence added to `src/api/mod.rs` has to be named in
that list. With a corpus, a path changed in one recorded case and a query argument renamed
in one generated service each have to fail the replay. Without `cargo` it exits 2 naming the install. Clippy's lints
change with the toolchain, so Clippy is asserted on the toolchain the proof runs on, which the proof prints, and on no
other. The crate's minimum Rust version (`rust-version` in `Cargo.toml`) is asserted by a build on that version, which
is the continuous-integration job's to run.

The proof builds in a directory of its own, `target/splicewire-rust-proof`, and never in the crate's own build
directory. Cargo takes two copies of one package that share a build directory for the same package. Measured on Cargo
1.97.1: after a proof that built in the crate's `target`, `cargo test` in the crate ran the copy's test binary without
building its own. One Rust proof runs at a time on a machine: a run holds a lock for as long as it lasts and a second
run waits, because a model's copy is at one path (Cargo builds a package again for each path it is found at and keeps
every build). The Go proof copies the module into a directory of its own for each run, so two Go proofs share no file.

The proof runs over three surfaces: a small constructed one, a stress surface built by hand for the branches no model
reaches, and the frozen fixture. The stress surface has no PHP client, so nothing records a corpus for it: its table
is formatted, linted and compiled, and its replay tests are not run. The golden test, its regeneration command
(`composer polyglot:rust-golden`) and the proof take their files from one place, so the bytes that are compared are
the bytes that are compiled. The golden test never writes.

**No formatter runs on the Go files.** The emitter writes each file the way `gofmt` leaves it, the columns of a block of
constants included, and `gofmt -l` printing nothing on every Go the client builds on is part of the proof. `gofmt` does
not break a line, so the Go emitter has no refusal for layout: no name is too long for it.

**Generated Go docs.** A method carries the operation's description, then `Sends VERB /path.`, then one
`Fixes Name to value.` for each argument it binds, where `Name` is the argument's Go name. An input's field carries the
argument's description, or `Keyed by facet: a, b.` for a family that has none, and then `Sent as value when unset.`
where an unset field sends something. A record and its fields carry the component's descriptions. An enum and its block
of constants each carry a fixed line, and a constant carries none. A service, an input, a builder and the client carry a
fixed line that says what they are. The lines the emitter adds are plain text with no code marks. A Go doc comment is
not Markdown, and `gofmt` rewrites one it reads another way than it was written, so the emitter writes a description in
the form `gofmt` would have given it:

- White space is single spaces and line ends, and no line is indented, so nothing is a code block or a list. A byte that
  is not UTF-8 is written `?`.
- A doubled backtick or a doubled apostrophe is written as the curly quote `gofmt` makes of it. Every pair is, a run of
  three backticks included.
- Link definitions (`[text]: url`) go last, the ones the text uses before the ones it does not. A text that holds
  nothing but link definitions is not written.
- A line that begins `# ` is a heading and is kept. A paragraph of one line between two others that `gofmt` would take
  for a heading of the old kind (a capital first, a letter or a digit last, and no punctuation but a possessive `'s` and
  a full stop inside a word) is written `# …`, which is what `gofmt` makes of it.
- A line that begins `+build` or `go:build` gets a backslash in front, because `go vet` reads it as a build constraint
  in the wrong place.
- A description's line keeps its own length.

`gofmt` decides what a heading of the old kind is with the Unicode tables of the Go that runs it, and the emitter with
PHP's, so the two can part on a letter one of them does not know yet.

**The Go proof.** `composer polyglot:go-client -- <module dir>` copies the module, replaces `api/`, the replay's table
and `MANIFEST.json` in the copy with the emitter's files exactly as written, and runs `gofmt -l .`, which has to print
nothing, then `go build ./...`, `go vet ./...` and `go test -count=1 ./...`. It runs all four on two Go versions, each
with its own `gofmt`: the one on the PATH, and the last release of the line `go.mod` names as the module's minimum
(go1.22.12), which the `go` command fetches once and keeps. It runs over the same three surfaces as the Rust proof.
Compiling the stress surface says nothing about what its branches send, so behaviour tests kept beside the emitter's
tests (`tests/Codegen/Polyglot/Go/behaviour/stress_test.go`) call its client through the runtime's recorder, and
`go test` has to pass one test for each test that file holds. Controls show the checks can fail, on each Go: a generated
line indented one column too far has to be listed by `gofmt -l`, a struct with one JSON key on two fields added to
`api/client.go` has to fail `go vet`, a name nothing declares has to fail the build, the same name added to the table
has to fail `go vet` there, and one default the stress client sends, changed, has to fail the behaviour tests. For a
model that has a corpus it puts the corpus in the copy's `conformance/cases/`, and `go test -v ./conformance/` has to
pass one subtest for each file of the corpus and one for each case it holds. With a corpus, a path changed in one
recorded case and a query argument renamed in one generated service each have to fail the replay on a case. The stress
surface has no corpus: its table is formatted, vetted and compiled, and its replay is not run. Before anything is built,
the module's own `conformance/cases/` has to be the corpus this package keeps for the committed model, byte for byte and
nothing else, or the proof fails. Every command runs with the module proxy off, because the module depends on nothing
but the standard library. Without `go`, or without the minimum Go, it exits 2 naming the install, and it never writes to
`<module dir>`. `go vet`'s checks change with the toolchain, as Clippy's do, so they are asserted on the two versions
the proof runs on, which the proof prints, and on no other. The golden test, its regeneration command
(`composer polyglot:go-golden`, which writes only with `--write`) and the proof take their files from one place, so the
bytes that are compared are the bytes that are compiled. The golden test never writes.

## 9. A wire conformance case

The corpus is one JSON file per domain, `conformance/cases/<Domain>.json`. The same bytes sit in both client
repositories. They are recorded in this package, which keeps the corpus of each model that has a PHP client under
`tests/Codegen/Polyglot/Fixtures/conformance/<model>/`.

```json
{
  "contract": 1,
  "domain": "Fragments",
  "cases": [
    {
      "id": "Fragments.updateFragment.minimal",
      "request": "POST /splice/tower/fragments/{id}",
      "method": "updateFragment",
      "auth": "bearer",
      "arguments": { "id": "id-1" },
      "expect": {
        "method": "POST",
        "path": "/splice/tower/fragments/id-1",
        "query": [],
        "headers": { "accept": "application/json", "authorization": "Bearer corpus-token", "content-type": "application/json" },
        "body": { "kind": "json", "json": { "id": "id-1", "name": null } }
      }
    }
  ],
  "uncased": []
}
```

The example shows the shape; its body is cut to two of the 17 members the real request carries.

- **Cases.** Each method has a `minimal` case: its required arguments, sent by a client that holds a bearer token. It
  has a `full` case, with every argument set, when that differs. The first method of each domain that has a case has
  its minimal case twice more: `guest`, sent by a guest client, and `anonymous`, sent by a client with no token. A
  case's id is `<Domain>.<method>.<kind>`.
- **`auth`** says how the client that sends the case is built. `bearer` holds the token `corpus-token`, `guest` holds
  the guest token `corpus-guest-token`, and `none` holds neither. Every client's base URL is
  `https://corpus.example.test`. It has no path, so a recorded path is the operation's own.
- **Arguments** are keyed by `Arg.name` and synthesised from the argument's name and type alone, so regeneration is
  deterministic: nothing is random, and nothing is read from the clock or the environment. An argument a case does
  not give is absent, never `null`. An argument the method binds is in no case. A file argument is
  `{"filename": …, "content": …}`.
- **What the values keep clear of.** A path argument's value holds unreserved URL characters only, so the corpus does
  not exercise percent-encoding (section 10). A record, a map and an untyped object are never empty, because PHP
  holds all three as an array and sends an empty one as `[]`, where Go and Rust send `{}` (section 10). A number with
  a fraction is a whole number below 100 and a half, so the corpus does not exercise how each language writes a very
  large number, a very small one or one with a long fraction in a query or a multipart part.
- **`uncased`** names each method that has no case, as `{method, reason, detail}`, so a method without a case is
  never a method nobody looked at. The reasons are a closed list: `pathArgumentType` (a path argument that is not a
  string, a UUID, an integer or an enum), `pathValueReserved` (a path argument's enum has no value made of unreserved
  characters alone), `typeHasNoValue` (bytes, or a file that is not the request's file part), `requiredCycle` (a
  record that holds itself through required fields alone) and `emptyRecord` (a record with no field that can be set).
  The fixture's corpus names no method.
- **`expect` is recorded, never written by hand.** `composer polyglot:wire-corpus -- --autoload=<vendor/autoload.php>`
  calls the model's generated PHP client with every case, with a handler in place of the network that keeps the
  request and answers `200`. It compares what was sent with the committed files, exits 1 naming each case that
  differs, and writes only with `--write`. The PHP client needs Saloon and the hand-written connector, which this
  package does not install, so the command is given an autoloader that has both and exits 2 without one. A
  `splicewire/splicewire-app` checkout's has both.
- **The test never writes and records nothing.** `WireCorpusTest` holds the committed files to the cases the surface
  gives today and to the shape of this section. Recording again inside a test suite is for a host that installs the
  PHP client.
- **How PHP is called.** Each parameter of the PHP method takes the case argument of its name. A file argument's
  content goes to the parameter of its name and its file name to `fileName`. The arguments no parameter is named for
  go, by name, into the method's one required `array` parameter. Any other required parameter the case gives nothing
  for takes `null`: the PHP generator declares an optional parameter ahead of a required one, PHP then treats it as
  required, and `null` is what a PHP caller has to write there. A call that sends no request, or more than one, is an
  error and not a case.
- **A recorded request** holds the method, the path as sent, the query as decoded `[name, value]` pairs in the order
  sent, the four compared headers by lower-case name, and the body.
- **Body kinds:** `none`; `json` with the decoded value; `multipart` with `parts`, each `{name, filename?, content}`.

Go and Rust replay the corpus. A generated table calls each case's method with the case's arguments against a
transport that records the request and answers `200` with `{}`. A hand-written harness compares the one request that
was sent with `expect`:

| Part | Compared as |
| --- | --- |
| method, path | exact strings |
| query | decoded name and value pairs, as a multiset |
| headers | only `accept`, `authorization`, `content-type` and `x-guest-token`, each the same on both sides or on neither; `content-type` by media type, without parameters and in any letter case |
| JSON body | decoded values; numbers by value and exactly, so `2`, `2.0` and `2e0` are one number, `9007199254740993` is not `9007199254740992`, and no number is rounded to be compared; member order ignored; `{}` is not `[]` |
| multipart | parts in order, by name, file name and content |

A case also fails when:

- the table has no call for the method the case names;
- an argument of the case is never read, so it would go unsent and unnoticed, or is given as `null`;
- the call sent no request, or more than one;
- the case records a header outside the four, which nothing would compare.

A file of the corpus is refused whole when it holds a key this section does not name, another version of the
contract, another domain's name, an `uncased` entry that is not `method`, `reason` and `detail` alone, each a string,
with a method and a detail that are not blank and a reason from the closed list, or neither a case nor an uncased
method. What a call returns is not compared. The replay's own reader and comparison are tested beside it: in the same
package in Go, and in the `harness` test binary in Rust. The Rust replay runs with `cargo test`;
`cargo test --test conformance -- --show-output` prints how many cases each domain replayed. The Go replay runs with
`go test`; `go test -v -run TestReplay ./conformance/` prints one line for each case.

## 10. Deliberate differences from the PHP client

- A path argument is percent-encoded; PHP interpolates it as written. The corpus uses unreserved values, so it does
  not exercise the difference. An empty path argument, `.` and `..` are refused; PHP interpolates those too.
- A non-2xx response is always an error, for a request sent through the runtime too. PHP's raw methods and its
  `send` return the response, and only its typed methods throw.
- A blank bearer token is a configuration error. PHP reads it as no token and sends the request without one.
- A list method whose `data` is neither missing nor a list is a decode error. PHP returns an empty list for a scalar
  and takes an object's members as the items.
- Typed values are generated from the spec's components. PHP's typed methods return hand-written spine classes.
- A query family's values are strings. PHP accepts any value there, including a nested array.
- A declared refusal is told apart on every method. PHP tells one apart only in a typed method that has no `result`
  hint.
- Services and their methods are in registry order. PHP's resources and their methods are in the model's order.
- An upload's file carries its own file name. PHP takes the name as a second argument.
- The Go and Rust clients name themselves in `User-Agent` (section 7). The PHP client sets none, so its requests
  carry its HTTP library's.
- An empty record, map or untyped object that a caller gives is sent as `{}`. PHP holds all three as an array and
  sends an empty one as `[]`. A Laravel application decodes a JSON body into PHP arrays, where the two are one value,
  so the API reads no difference; the bytes differ. An optional list or map the caller leaves unset is `[]` in all
  three clients (section 3). The corpus keeps the values it gives non-empty (section 9), so it does not exercise the
  difference, and a test of each runtime holds the `{}`.

## 11. Version 1 leaves out

- Streaming (server-sent event) operations. A registered operation stops generation until this document covers it
  when its route declares a stream (`streamEvents` holds event names), when the host had no route to read for it
  (`streamEvents` is `null`), or when its spec declares a `text/event-stream` response. Measured on the fixture
  (`splicewire/splicewire-app` `5e765013a7`, 2026-12-06): the routes of 3 of 623 operations declare a stream, and
  none of the 3 is among the 96 registered. The spec shows `text/event-stream` on 2 of the 3. The third,
  `POST /splice/tower/threads/{id}/completions/stream`, declares four events with `->beam()->streams()` and appears in
  the spec with a `503` JSON response only: the spec generator reads a `#[StreamsFromData]` attribute and a Stream
  operation's `output:`, and does not read a stream declared on the route. So the refusal reads the route and not only
  the spec. A route that streams and declares nothing to beam is seen by neither reading, so registering a streaming
  route is still a change to this document first.
- The device-flow helper and webhook signature verification.
- The client-side rate limit (500 a minute, 5,000 a day in PHP). The platform's own limits still apply.
- `typedAliases`, alias files, factories, the resource-level `body` hint and spine adapters.
- Automatic paging and parsed timestamps.
- Typed unions, intersections and unnamed records.
- A way to send "absent" for a body member (ADR-0248, decision 3).
- A way to send `null` for an optional field of a record inside an argument. An unset one is left out (section 5).
- `bytes`. A field or an argument of that type stops generation (section 5).

## 12. Why generation stops

The resolver stops with an `UncoveredShape` whose message is `[VERB /path] detail (reason)`. The reason is a case of
the backed enum `UncoveredReason`. The list is closed: contract version 1 has these 35, each has a constructed case in
`tests/Codegen/Polyglot/SurfaceResolverRefusalTest.php`, and adding or removing one is a change to this document. None
occurs among the fixture's 96 registered operations, which the resolver proves by returning a surface for them.

| Reason | Stops for |
| --- | --- |
| `includeOption` | The options carry `include`, which the PHP stack removed in favour of the `domains` registry. |
| `domainsNotRegistry` | `domains` is not a map of domain name to a list of `"VERB /path"` keys. |
| `registeredTwice` | One operation is registered twice, in one domain or in two. |
| `registeredOperationMissing` | The registry lists operations the model does not have. The message lists every one. |
| `modelNotPolyglot` | A registered operation lacks a `meta` key the polyglot model source writes, or the key does not fit its `params`. |
| `methodsOverride` | A `methods` override names an operation that is not registered, holds a key other than `name` and `returns`, or changes nothing. |
| `danglingReference` | A type reached from a registered operation references a component the model does not have. |
| `headerOrCookieParameter` | A parameter the spec places in a header or a cookie. |
| `unnamedParameter` | A parameter the spec declares and the model does not carry, or carries without a name. |
| `requestMediaType` | A request media type other than JSON and multipart form data, or a body whose own media type the spec does not list. |
| `stream` | The operation streams, or the host had no route to read for it. |
| `argumentType` | An argument whose type has no wire form where it is sent: a path, a query string or a multipart part. |
| `collapsedMultipart` | `collapseBody` on an operation whose body is multipart. |
| `placeholderWithoutParameter` | The path holds a placeholder no parameter is named for, or one the PHP generator does not read as a placeholder. |
| `pathOrder` | The spec lists the path parameters in an order other than the path's. |
| `parameterNameTwice` | Two parameters of one operation share a name. |
| `locationDisagrees` | The spec places a parameter in the query that the path interpolates, or in the path one it does not. |
| `argumentNameTwice` | Two arguments of one request share a name, or are equal once cased. |
| `argumentNameNotIdentifier` | An argument's name is not an identifier. |
| `reservedArgumentName` | An argument would be a property the PHP client's HTTP library declares on its request, and PHP does not rename it there. |
| `familyNameTaken` | A bracketed query family's name is another argument's name, or two prefixes camel-case to one name. |
| `collapseNameTaken` | The `collapseBody` name is a path argument's name. |
| `bodyWireIsPlaceholder` | A body argument is sent under a wire key the path interpolates; PHP would build the path from the body argument. |
| `multipartFileMissing` | `multipartFile` names a member that is not a body argument. |
| `hintNamesNoArgument` | A `pathParams`, `parameters` or `bind` entry names no argument of the request. |
| `variantRenamesArgument` | A variant gives an argument a name other than the one the primary method gives it. |
| `requestNameTwice` | Two requests of one domain share a request class name; PHP writes one file over the other. |
| `typedNameWithoutTypedMethod` | A `typed` or `typedAliases` hint on a method PHP has no typed method for. |
| `resultType` | A `result` hint the PHP generator rejects: a type other than `array` and `string`, or a malformed `path` or `required`. |
| `genericRefusal` | A declared refusal whose required members are all generic error keys, so no response could be told apart by them. |
| `methodNameTwice` | Two methods of one service. |
| `typeNameTwice` | Two emitted types, records and enums together. |
| `fieldNameTwice` | Two fields of one emitted record, or a field with no letter or digit to name it by. |
| `enumCaseTwice` | Two cases of one emitted enum, or a case with no letter or digit to name it by. |
| `inputNameIsTypeName` | A request's Go input name, `<Domain><Request.name>Input`, is an emitted type's name. |

Some of these stop where the PHP generator writes something today, and mark a place the PHP client itself is wrong
rather than a choice made for Go and Rust. Among them: `reservedArgumentName` (a class that does not work), the
optional boolean part under `argumentType` (a value the HTTP library refuses), `requestNameTwice` (one file written
over another), and `argumentNameTwice` for two body members (one value sent for both).

### The Rust emitter

The resolver stops for what the surface cannot describe. The Rust emitter stops for what the surface describes and
Rust, the runtime's helpers or the measured layouts cannot carry. It throws an `Unemittable` whose message is
`[where] detail (reason)`, where `where` names what was being written: an operation (`VERB /path`), a method
(`Domain.method`), a record, an enum, a service, or the `deny` or the `crate` option. The reason is a case of the
backed enum `Rust\UnemittableReason`. The list is closed: contract version 1 has these 19, each has a constructed
case in `tests/Codegen/Polyglot/Rust/RustClientRefusalTest.php`, and adding or removing one is a change to this
document. None occurs on the fixture, which the emitter proves by writing it. A surface with a case is never written
in part.

| Reason | Stops for |
| --- | --- |
| `contractVersion` | The surface was resolved for a contract version this emitter does not write. |
| `moduleName` | A domain whose module would be `enums`, `mod`, `runtime` or `types`. |
| `accessorName` | A domain whose accessor would be a method the runtime's client already has. |
| `emptyService` | A domain with no method. |
| `nameTwice` | Two items of one scope that Rust would give one name (section 3). |
| `reservedName` | A record, an enum, a service or an input named for a type or constructor every generated file uses, such as `Option`. |
| `emptyName` | A name with no ASCII letter or digit to make an identifier from. |
| `unknownType` | A record or an enum that is referred to and that the surface does not declare. A resolved surface has none. |
| `typeHasNoRustForm` | `bytes` anywhere, a `file` that is not the one file of an upload, a list, map or optional that does not say what it holds, or a method that returns a record and names none. |
| `argumentHasNoHelper` | An argument whose type, or whose unset value, no runtime helper sends from where the argument travels; and a body whose members and arguments do not account for each other. |
| `bindValue` | A bound constant that is not a value of its argument's type or not a declared case of its enum, or a bind that names no argument. |
| `refusalsDisagree` | Two methods of one request that declare different refusals. |
| `refusalStatus` | A refusal declared for something other than an HTTP status from 100 to 599. |
| `verb` | A request with an HTTP method other than `GET`, `POST`, `PUT`, `PATCH` and `DELETE`. |
| `emptyJsonBody` | A JSON body with no member to send. |
| `enumCases` | An enum with no case, with a case that is not a value of its backing type, or backed by neither a string nor an int. |
| `denyGlob` | A `deny` option that is not a list of non-empty strings, or a glob that matches a file other than one domain's own module. |
| `crateName` | A `crate` option that is not a package name (words of lower-case ASCII letters and digits joined by `-` or `_`, beginning with a letter, at most 64 characters), or whose library name is a word Rust keeps for itself. |
| `layout` | A line `rustfmt` would break in a way the emitter has not measured. |

The emitter writes any surface it is given, so it checks for itself what the resolver has usually refused already.
Three of these a surface the resolver returns never has: `contractVersion` (the resolver writes its own version),
`unknownType` (the resolver stops first, with `danglingReference`) and `refusalsDisagree` (the resolver gives every
method of an operation the operation's refusals, section 6). The resolver has no rule for what is Rust's alone, so a
host's own spec, registry or options can reach `moduleName`, `accessorName`, `reservedName`, `typeHasNoRustForm`,
`argumentHasNoHelper`, `bindValue`, `denyGlob`, `crateName` and `layout`. A domain named `Types` is a `moduleName`, a
query argument whose declared default is not a value of its type is an `argumentHasNoHelper`, and a `crate` option of
`async` is a `crateName`.

### The Go emitter

The Go emitter stops for what the surface describes and Go, `go vet`, the runtime's helpers or the one `api` package
cannot carry. It throws an `Unemittable` of its own with the same message, `[where] detail (reason)`, where `where`
names what was being written: an operation (`VERB /path`), a method (`Domain.method`), a record or one of its fields
(`type X`, `type X.field`), an enum, a service, the surface's list of refusals, or the `deny` or the `module` option.
The reason is a case of the backed enum `Go\UnemittableReason`. The list is closed: contract version 1 has these 17,
each has a constructed case in `tests/Codegen/Polyglot/Go/GoClientRefusalTest.php`, and adding or removing one is a
change to this document. None occurs on the fixture, which the emitter proves by writing it. A surface with a case is
never written in part.

| Reason | Stops for |
| --- | --- |
| `contractVersion` | The surface was resolved for a contract version this emitter does not write. |
| `emptyService` | A domain with no method. |
| `nameTwice` | Two items of one scope that Go would give one name (section 3). The package is one scope for every type, constant and function. |
| `reservedName` | Anything in the package named `Client` or `NewClient`, a domain whose field on the client would be `Do`, or a method `go vet` holds to the signature of a standard interface, such as `MarshalJSON`. |
| `emptyName` | A name with no ASCII letter or digit to make an identifier from. |
| `unknownType` | A record or an enum that is referred to and that the surface does not declare. A resolved surface has none. |
| `typeHasNoGoForm` | `bytes` anywhere, a `file` that is not the one file of an upload, a list, map or optional that does not say what it holds, or a method that returns a record and names none. |
| `fieldKey` | A field of a record whose wire key the Go versions the client builds on do not read the same way from a struct tag (section 5). |
| `argumentHasNoHelper` | An argument whose type, or whose unset value, no runtime helper sends from where the argument travels; and a body whose members and arguments do not account for each other. |
| `bindValue` | A bound constant that is not a value of its argument's type, not a declared case of its enum or not a value Go has a constant for (section 3), or a bind that names no argument. |
| `refusalsDisagree` | Two methods of one request that declare different refusals. |
| `refusalStatus` | A refusal declared for something other than an HTTP status from 100 to 599. |
| `verb` | A request with an HTTP method other than `GET`, `POST`, `PUT`, `PATCH` and `DELETE`. |
| `emptyJsonBody` | A JSON body with no member to send. |
| `enumCases` | An enum with no case, with a case that is not a value of its backing type, with a string case that is not UTF-8, or backed by neither a string nor an int. |
| `denyGlob` | A `deny` option that is not a list of non-empty strings, or a glob that matches a file other than one domain's own. |
| `modulePath` | A `module` option that is not a module path of the shape section 1 gives. |

The Go emitter also writes any surface it is given, and the same three never occur on a surface the resolver returns,
for the reasons given above: `contractVersion`, `unknownType` and `refusalsDisagree`. The resolver has no rule for what
is Go's alone, so a host's own spec, registry or options can reach `nameTwice`, `reservedName`, `typeHasNoGoForm`,
`fieldKey`, `argumentHasNoHelper`, `bindValue`, `denyGlob` and `modulePath`. A component whose short name is `Client` is
a `reservedName`, a record named `TagsService` beside a domain named `Tags` is a `nameTwice`, a component with a
property named `café` is a `fieldKey`, and a `module` option of `github.com/splicewire/go-connector/v1` is a
`modulePath`.
