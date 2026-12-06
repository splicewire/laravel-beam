## Splicewire Beam

Beam's rule: every data shape that crosses a boundary is a declared Data class. The full doctrine is
`docs/agents/particle-doctrine.md` in `vendor/splicewire/laravel-beam`.

### The three declaration sites, and no fourth
- `#[ParticleResource]`: `backing:`, `data:` (the read projection) and `input:` (the write DTO).
- `#[ParticleOp]`: `input:` and `output:`. On `kind: stream`, `output:` is a map of wire event names to Data classes.
- `#[ResponseFromData]`, `#[RequestFromData]` and `#[StreamsFromData]` on a controller method, for a surface that is
  not a particle. `php artisan splicewire:beam:make:page` generates this site for an Inertia page.

A JSON Schema registered at run time is not a fourth site. Do not return arrays or hand-built JSON from a new surface.

### The five generators: run one, never write the shape by hand
Each writes the declaration with every shape slot filled, prints the mount or wiring lines to paste, and then checks
what it wrote. It exits 1 on a finding. Do not pass `--no-verify`.
- `php artisan splicewire:beam:make:particle-resource`: the read Data class and its write DTO. Check: lint, then the
  class is discovered, mounted and audited for undeclared routes.
- `php artisan splicewire:beam:make:particle-op`: the op and the Data classes it names. Check: the same as a resource.
- `php artisan splicewire:beam:make:particle-backing`: a `ResourceBacking`. Check: the class loads and implements every
  capability it declares.
- `php artisan splicewire:beam:make:particle-relative`: a `#[ParticleRelative]` edge. Check: lint.
- `php artisan splicewire:beam:make:workflow`: a beam-workflows definition and its handlers. Check: lint.

Find any other command with `php artisan list splicewire --format=json`.

### The doctor loop
After any change to a declaration, run `php artisan splicewire:beam:generate:assets`, then
`php artisan splicewire:beam:doctor`. Fix each finding at its declaration and run both again until the doctor exits 0
and the generated files no longer change. A changed generated file is drift: commit it with the declaration.
`php artisan splicewire:beam:undeclared-surface --check` fails when the undeclared surface grows.
