# The flagship SDK fixture

The Go and Rust client emitters under `src/Codegen/Polyglot/` are tested against these four files. They are a frozen
snapshot of one commit of `splicewire/splicewire-app`, written by one run of that host's `sdk:capture-model` command.
Never edit them by hand, and never commit some of them without the others.

| File | Holds |
| --- | --- |
| `model.json` | The model both stacks read, as every generator receives it (`CodegenModel::toArray()`): the host's OpenAPI model, wrapped by the source that adds `meta.parameterLocations`, `meta.requestContent`, `meta.responseContent`, `meta.streamEvents` and, when it applies, `meta.unnamedParameters` to each operation |
| `options.json` | `codegen.options.splicewire-client` without `source` and `out_dir`, which name the host |
| `php-client.json` | The PHP client `SplicewireClientGenerator` emits from those two: file path to file contents, in path order |
| `provenance.json` | The host commit, the installed package commits, and the digests and counts of the other three |

Read them through `FlagshipSdkFixture`, not by path.

## Why the PHP client is frozen too

The Go and Rust surface is held to the PHP client for every registered operation
([contract](../../../../../docs/go-and-rust-client-contract.md), section 2). This package cannot generate the PHP client
from `model.json` and `options.json`: the `data` and `adapters` options name classes only the host installs, and the
typed methods need them. So the host generates it, checks it, and freezes it here.

## Regenerating

Beam cannot build the model either, because the model comes from the host's routes: the spec is generated from them,
and `meta.streamEvents` is read from the host's router. In a worktree of
`splicewire/splicewire-app` whose `vendor/` matches its lock, on a clean tree:

```sh
XDEBUG_MODE=off herd php artisan sdk:capture-model <this directory> --env=testing          # reports only
XDEBUG_MODE=off herd php artisan sdk:capture-model <this directory> --write --env=testing  # writes the four files
```

Without `--write` the command reports, for each file, whether it is `new`, `unchanged` or `changed` against the one
here, and writes nothing. A run takes about a minute, because it generates a fresh spec.

Before it writes, the command checks that the PHP client generated from the frozen model and options is byte-identical
to the one `codegen:generate --stack=splicewire-client` builds from the plain model and the full options, and that each
file decodes back to exactly what was encoded. If either check fails it writes nothing.

`provenance.json` records uncommitted host paths, and `FlagshipSdkFixtureTest` fails on a fixture captured from a tree
that had any. Commit the four files together.

## What the fixture does not promise

- **It is not the current flagship.** It is the commit `provenance.json` names. The flagship's own guards keep the
  emitted clients current; the tests here only need a real model that does not move under them.
- **Nothing in this package re-derives `php-client.json`.** `FlagshipSdkFixtureTest` checks that the four files belong
  together and that the model is the wrapped one. Whether the PHP client matches the model is checked where it can be:
  in the capture command, and in the host's `CaptureSdkModelCommandTest`.
- **The spec's digest is not recorded.** The spec generator writes random example values, so two specs of one commit
  differ in bytes while the model built from them does not. The model's digest is the identity.
