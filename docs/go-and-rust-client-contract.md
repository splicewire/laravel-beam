# The Go and Rust client contract

> Owner: `splicewire/laravel-beam`. Decided by
> [ADR-0248](adr/0248-go-and-rust-clients-are-emitted-by-beam-and-held-to-the-php-client-by-a-wire-corpus.md).
> This is contract version 1. The emitters under `src/Codegen/Polyglot/`, the runtimes in `splicewire/go-connector` and
> `splicewire/rust-connector`, and the wire corpus are all built to it.

Two rules decide every question this document leaves open:

- **The PHP client is the oracle.** For the same arguments, a Go or Rust request equals the PHP request on method,
  path, query, body and auth header. Where this document and the wire corpus disagree, the corpus is right and this
  document is corrected in the same change.
- **Generation refuses rather than guesses.** A name collision, an operation the registry lists but the spec lacks, or
  a shape this document does not cover stops generation with a message naming the operation. Nothing is renamed or
  dropped silently.

## 1. Inputs

Both stacks read the same two inputs the PHP stack reads.

| Input | Source | Used for |
| --- | --- | --- |
| The model | `CodegenModel` from the host's OpenAPI model source, wrapped by a source that adds `meta` keys for the new stacks only | operations, records, enums |
| The options | derived by the host at boot from `codegen.options.splicewire-client` | `domains`, `requests`, `deny` |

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

From `requests` hints the new stacks read `collapseBody`, `pathParams`, and under `resource`: `raw`, `typed`,
`parameters`, `bind`, `result` and `variants`. They ignore `adapter`, `typedAliases` and the resource-level `body`
(section 11). They ignore the options `data`, `adapters`, `aliases`, `factories`, `errors` and `namespace`.

Each stack adds options of its own:

| Option | Stack | Default | Meaning |
| --- | --- | --- | --- |
| `module` | Go | `github.com/splicewire/go-connector` | the module path generated imports use |
| `crate` | Rust | `splicewire-connector` | the package name; the library name is the same with `_` for `-` |
| `methods` | both | `[]` | per `"VERB /path"` overrides: `name`, and `returns: raw`. Empty until a derived name or return is wrong |

## 2. The surface description

One resolver turns the inputs into a language-neutral description. Both emitters and the corpus read only this.
Closed sets below are PHP backed enums in the resolver.

```
Surface   { contract: 1, services[], types[], enums[], refusals[] }
Service   { domain, methods[] }                    domains in registry order; methods in registry order
Request   { key: "VERB /path", verb, path, name, pathArgs[], queryArgs[], body }
Body      { kind: none | json | collapsed | multipart, args[], fileArg? }
Arg       { name, wire, type, required, unset, location: path | query | queryFamily | body | part }
Method    { name, request, binds{argName: constant}, returns, refusals{status: typeName}, doc }
Returns   { kind: raw | record | recordList | json | string, type?, path?, required[]? }
```

- `Request.name` is the PHP request class name from `SdkNaming::classNameFor()`.
- `Arg.name` is a lowerCamel identifier; `Arg.wire` is the exact wire key and is never derived from `name`.
- `Arg.unset` is the JSON value the PHP client sends when the caller leaves an optional argument out (section 4).
- A request has one primary method and one more per `variants` entry.

**Parity.** A test compares the description with `SplicewireClientGenerator`'s output for every registered operation:
domain, request class name, argument names and order, wire keys, which arguments are required, and method names. The
test reads the PHP client frozen beside the model in `tests/Codegen/Polyglot/Fixtures/flagship-sdk/`, which the host's
`sdk:capture-model` command generates from that model and those options. This package cannot generate it: the `data`
and `adapters` options name classes only the host installs. The test shares no code with the generator.

## 3. Methods and arguments

**Method name.** PHP emits a raw method and, for most operations, a typed one. Go and Rust emit one method. Its neutral
name is the PHP typed method name where PHP emits a typed method, otherwise the PHP raw method name. A `methods`
override replaces it.

**Arguments.** They follow the PHP request constructor: path arguments in path order, then body arguments, then query
arguments. A parameter is a path argument when the path interpolates `{name}` and a query argument otherwise, which is
the PHP generator's rule. The wrapping model source records each parameter's OpenAPI `in:` (`meta.parameterLocations`);
an operation with a `header` or `cookie` parameter stops generation. `pathParams` and `resource.parameters` rename
arguments as they do in PHP. A bracketed query family (`filter[status]`, `filter[kind]`) is one argument named for the
prefix.

**Signature.** Path arguments are positional. Every other argument is a field of one input value per request, named
`<Request.name>Input`. The input is left out of the signature when the request has no body and no query arguments.

**Binds.** A method with `bind` sends the bound constant for that argument. If the caller sets the same field to a
different value the method returns a configuration error before sending.

**Collisions.** Two methods in one service, or two types, whose names are equal after the language's casing stop
generation. The fix is a `methods` override, never an automatic suffix.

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
(`type_`). A Rust identifier that is a keyword is written raw (`r#type`); `self`, `Self`, `super` and `crate` cannot be
raw and take a trailing underscore.

**Type names.** A type is named for its component's short name. The spec hash-suffixes some components
(`Name__<64 hex>`); the suffix is dropped. If dropping it collides with another component, the type keeps the first
eight hex digits as `Name_<8 hex>`.

## 4. The wire

| Part | Rule |
| --- | --- |
| URL | the base URL without a trailing `/`, then the path |
| Path argument | percent-encoded as one path segment |
| Query argument | sent unless its value is null. Strings as written, integers in decimal, booleans as `1` and `0`, floats in the shortest form (`1.0` is `1`). A list is `key[0]=a&key[1]=b`. A family argument is a string-to-string map sent as `prefix[key]=value` |
| JSON body | every body argument is a member, always. An unset optional argument sends its `unset` value |
| Collapsed body | the one argument is the body, sent as given |
| Multipart body | the file argument is one part with a file name. A list is one part per element under the same name. A null scalar is left out. A boolean is `1` or `0` |
| No body | no body and no `Content-Type` |
| Headers | `Accept: application/json` always. `Content-Type` comes from the body kind and is never set client-wide |
| Auth | bearer: `Authorization: Bearer <token>`. Guest: `X-Guest-Token: <token>`. Never both |

**The `unset` value** of an optional argument is, in order: the default the spec declares for it (`meta.parameterDefaults`,
which is `null` for an optional nullable property); otherwise `null` for a string, uuid, int, float, bool or enum;
otherwise `[]`. This is `SplicewireClientGenerator`'s rule, including its odd corner: an optional `timestamp` or `json`
argument with no declared default sends `[]`. The corpus work lists every argument that corner reaches, so it is a
measured number before anyone decides whether PHP should change. A body argument that shares its wire name with a path
argument takes the path argument's value, as in PHP. An unset collapsed body is `[]`.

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
| `bytes` | `[]byte`; a multipart file is `runtime.File` | `Vec<u8>`; a multipart file is `runtime::File` |
| `json` | `json.RawMessage` in a response, `any` in an input | `serde_json::Value` |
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
- **Enums accept values they do not know.** A Go enum is a named string, so an unknown value passes through. The Rust
  emitter writes `Serialize` and `Deserialize` by hand so `Unknown` keeps the value it received.
- **Cycles.** The emitter finds reference cycles among records and breaks each at the field that closes it, in model
  order, so the choice is deterministic.
- **Untyped fields are counted.** The manifest records how many fields fell back to untyped JSON (section 8).
- **Decoding** ignores members a type does not declare. A required member that is missing is the zero value in Go and
  a decode error in Rust; each language keeps its own convention.

## 6. Responses and errors

A method's return is resolved in this order:

1. A `result` hint: untyped JSON (or a string when the hint's type is `string`) taken at `result.path`, or the whole
   body when there is no path. When `result.required` names members, a value without them is a decode error.
2. The model names a component under the `data` envelope: that type, or a list of it when the operation returns many.
3. Otherwise the raw response: status, headers and body bytes.

A list method returns the items. It does not page: the caller passes `page` and `perPage` as in PHP.

Every method returns an error for a response outside 200 to 299. There are four kinds of error, the same in both
languages:

| Kind | When | Carries |
| --- | --- | --- |
| Transport | the request did not complete | the cause |
| API | a status outside 200 to 299 with no declared refusal matching | status, headers, body bytes |
| Refusal | the operation declares a refusal for this status and the body is a JSON object holding every member that refusal requires | status and the decoded component |
| Decode | a 2xx body that does not decode to the return type | the response |

One refusal type is emitted per declared component. A caller reaches it with `errors.As` in Go and
`Error::refusal::<T>()` in Rust. The emitter applies the PHP generator's rule: a refusal whose required members are all
generic error keys (`success`, `message`, `errors`, `data`, `statusCode`, `meta`) stops generation.

Each request also has a public builder that returns the unsent request, so a caller who needs headers or pagination
members sends it through the runtime and reads the raw response.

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
- A custom transport replaces the default timeouts with whatever it does itself.
- TLS is always verified. A caller who needs otherwise supplies a transport.
- The Rust request holds its body as a value (`None`, `Json`, `Multipart(parts)`), and the default transport encodes
  it. The Go request is a `*http.Request` by the time it reaches the seam.
- Dependencies: Go uses the standard library only. Rust uses `reqwest`, `serde` and `serde_json`. Neither depends on
  Laravel Go or Laravel Rust. Each client's minimum toolchain is whatever its own dependencies need.

## 8. Repository layout

`D` marks a directory the emitter owns: every file in it is generated, and a file there that the manifest does not
list is an orphan.

```
splicewire/go-connector                      splicewire/rust-connector
  go.mod                                       Cargo.toml
  splicewire.go      package splicewire        src/lib.rs
  runtime/           hand-written              src/runtime/        hand-written
  api/            D  services, inputs,         src/api/         D  one module per domain,
                     types, enums, refusals                        types, enums, refusals
  conformance/    D  cases/<Domain>.json,      tests/conformance/ D  cases/<Domain>.json,
                     conformance_test.go                            main.rs
```

`splicewire.go` and `src/lib.rs` are hand-written and thin: they join the runtime and the generated code so a caller
builds one client. In Go, `splicewire.New(baseURL, opts...)` returns the generated `*api.Client`.

**Manifest.** Each stack writes `MANIFEST.json` at the repository root. It holds the stack id, the contract version,
the sorted list of generated paths, and counts: services, requests, methods, types, enums, refusals and untyped
fields. It holds no timestamp and no commit id, so two runs over the same inputs are byte-identical.

**Header.** Every generated Go file begins `// Code generated by splicewire-client-go. DO NOT EDIT.` Every generated
Rust file begins `// @generated by splicewire-client-rust. Do not edit.`

**Bytes.** The emitter's output is what is committed. `gofmt -l` printing nothing and `cargo fmt --check` passing are
part of each repository's toolchain proof.

## 9. A wire conformance case

The corpus is one JSON file per domain. The same bytes sit in both client repositories.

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
  ]
}
```

The example shows the shape; its body is cut to two of the 17 members the real request carries.

- **Cases.** Each method has a `minimal` case (required arguments only) and a `full` case (every argument set). A
  method with nothing optional has one case.
- **Arguments** are keyed by `Arg.name` and synthesised from the argument's name and type alone, so regeneration is
  deterministic. String values use only unreserved URL characters.
- **`expect` is recorded, never written by hand.** A command sends each case through the PHP client with a mock
  handler in place of the network and records the request PHP would have put on the wire. A PHP test replays the
  corpus the same way and fails on any difference; the test has no write mode.
- **Body kinds:** `none`; `json` with the decoded value; `multipart` with `parts`, each `{name, filename?, content}`.

Go and Rust build each case's arguments in a generated test table, call the method against a transport that records
the request and answers with a canned body, and compare with `expect`:

| Part | Compared as |
| --- | --- |
| method, path | exact strings |
| query | decoded name and value pairs, as a multiset |
| headers | only the three shown and `x-guest-token`; `content-type` by media type, without parameters |
| JSON body | decoded values; numbers by value; member order ignored |
| multipart | parts in order, by name, file name and content |

## 10. Deliberate differences from the PHP client

- A path argument is percent-encoded; PHP interpolates it as written. The corpus uses unreserved values, so it does
  not exercise the difference.
- A non-2xx response is always an error. PHP's raw methods return the response and only its typed methods throw.
- Typed values are generated from the spec's components. PHP's typed methods return hand-written spine classes.
- A query family's values are strings. PHP accepts any value there, including a nested array.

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
