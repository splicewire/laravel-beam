# ADR-0248: Go and Rust clients are emitted by beam and held to the PHP client by a wire corpus

Status: accepted (rust-go-connectors 01, 2026-12-06). The owner approved the plan and chose the repository names; every
other point here is owner-overrulable. Decisions 2 and 3 and the third alternative were narrowed on 2026-12-08, after a
second reviewer's findings (rust-go-connectors 18).

## Context

Laravel Rust (beta 2026-12-01) and Laravel Go (beta 2026-12-02) give Laravel teams two new runtimes. A team on either
needs a native client for the platform API. The platform has one client today, `splicewire/laravel-connector`, which
`SplicewireClientGenerator` emits from the OpenAPI spec through the shared `CodegenModel`.

That generator reads more than the spec. The host's `codegen.options.splicewire-client` holds a registry that assigns
each operation to one domain (24 domains, 96 operations at `splicewire/splicewire-app` `953f67291e`), per-operation
hints that name methods, bind arguments and correct response shapes the spec gets wrong (71 hinted operations), and the
declared refusals an operation throws as typed errors. The registry is also the filter: an operation it does not list
is not in the client.

Research in August 2026 (`splicewire/splicewire-app`, the commit before `b2ca7c980`,
`.scratch/codegen-substrate/research/01-research-wheel-verdict.md`) set "invoke an existing per-language generator" as
the default for new stacks, with one exception: hand-write where existing generators are bad.

## Decision

1. **The emitters are PHP classes in this package.** Two `Rushing\Codegen\Contracts\Generator` implementations under
   `src/Codegen/Polyglot/` emit the stacks `splicewire-client-go` and `splicewire-client-rust`. `TsClientGenerator` is
   the precedent for a PHP class that emits another language. The August exception applies: a stock OpenAPI generator
   sees only the spec, so it would emit every path under names the registry does not use, miss the hints that correct
   the spec, and know nothing of declared refusals. Feeding it a rewritten spec would move that knowledge into a second
   place.

2. **One surface description feeds both emitters.** A resolver turns the model and the options into a language-neutral
   list of services, requests, methods, types and refusals. It is new code. `SplicewireClientGenerator` is not edited,
   and a parity test compares the resolver's answer with that generator's output for every registered operation, on
   what the contract lists as compared (section 2).

3. **The PHP client is the oracle for the wire.** For the same arguments, a Go or Rust request carries the same
   method, path, query, body and auth header as the PHP request, apart from the differences the contract lists
   (section 10). A corpus of cases records what the PHP client sends, and the Go and Rust test suites replay it, so
   the equality is proved for the cases the corpus holds. Where the contract document and the corpus disagree, the
   corpus is right and the document is corrected.

   This fixes how an unset optional argument travels. Measured on `splicewire/laravel-connector` `bfe8a1c0f1`:
   `(string) (new UpdateFragment('id-1', name: 'x'))->body()` is a JSON object in which all 15 unset members are present
   as `null`, and an unset query parameter is left out. Go and Rust do the same. A caller cannot send "absent" for a
   body member in version 1, exactly as in PHP.

4. **Each client lives in its own repository beside the PHP one:** `splicewire/go-connector` and
   `splicewire/rust-connector`. Each holds a small hand-written runtime and directories the emitter owns outright. The
   committed files in those directories are the emitter's bytes: no formatter runs between generation and commit, so
   the emitters write code that `gofmt` and `rustfmt` leave unchanged, and the toolchain proof checks that.

5. **The clients depend on neither framework.** The Go client uses the standard library; the Rust client uses
   `reqwest`, `serde` and `serde_json`. Each exposes one transport seam, which is what lets a Laravel Go or Laravel Rust
   application route the client through the framework's HTTP fake.

6. **Names that publishing may change are generator options:** the Go module path and the Rust crate name.

The [Go and Rust client contract](../go-and-rust-client-contract.md) holds the detail the emitter and runtime work
builds to: type mapping, naming, the runtime API, repository layout, the corpus case shape and what version 1 omits.

## Alternatives

- **`openapi-generator` or a per-language generator as a subprocess.** Rejected for the reason in decision 1. It also
  adds a JVM or a second toolchain to every regeneration, where the PHP emitters need none.
- **Extend `SplicewireClientGenerator` to emit three languages.** Rejected: that file is under active work by other
  maps, and its PHP-only conveniences (Saloon traits, spine adapters, alias files) are most of its length.
- **Extract the PHP generator's planning into the shared resolver now.** Deferred. The parity test holds the
  resolver to the PHP generator without editing it, on what the contract lists as compared (section 2): the requests,
  their arguments, bodies and queries, the methods with the arguments they take and pass on, and the refusals PHP
  dispatches. It does not compare the record and enum types, what the raw method PHP writes beside a typed one
  returns, the names `typedAliases` adds, a family's facets or the descriptions. Replacing the PHP generator's
  planning with the resolver is a refactor that needs tests for those first.
- **Omit unset optional body members in Go and Rust.** Rejected for version 1: it is the idiomatic default in both
  languages, but it makes the three clients send different bodies for the same call, and the corpus could then only
  compare after a normalisation that hides real differences. Offering absent, null and a value as three states is a
  change to all three clients together.
- **Run `gofmt` and `rustfmt` at adoption.** Rejected: the drift guard runs in the host's PHP suite, which must compare
  committed files with fresh generator output on a machine that has neither toolchain.

## Scope

This ADR governs `src/Codegen/Polyglot/` and the contract document. It is repo-local. `splicewire/go-connector` and
`splicewire/rust-connector` cite it as `splicewire/laravel-beam docs/adr/0248-go-and-rust-clients-are-emitted-by-beam-and-held-to-the-php-client-by-a-wire-corpus.md`.
It does not change the PHP client, `SplicewireClientGenerator`, or the host's `codegen.options.splicewire-client`.
