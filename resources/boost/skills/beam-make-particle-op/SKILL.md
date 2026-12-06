---
name: beam-make-particle-op
description: Add a Beam particle operation (a #[ParticleOp] class with its input and output Data classes) to a resource. Use when a resource needs an action beyond create, read, update and delete, including a streamed one.
---

# Make a particle op

1. Generate it. Never write the attribute or its Data classes by hand:

   ```
   php artisan splicewire:beam:make:particle-op Archive --resource=projects --kind=write --no-interaction
   ```

   - `--kind=read|write|task|stream` decides the handler signature and the shape of `output:`. A stream's `output:` is
     a map of wire event names (`--event=`) to Data classes.
   - `--affordance=action` draws the op as an action on its resource's framed screen; `false` keeps it API-only.
   - `--no-subject` makes a collection-level op. Mount it above the resource's `{id}` routes, as printed.
   - `--agent --summary="…"` offers the op to agents through the generic record tools.
2. Read the exit code. The generator lints, registers the op through real attribute discovery, mounts it and audits its
   routes. A non-zero exit is a finding about the emitted shape. Fix the cause and run it again with `--force`. Do not
   pass `--no-verify`.
3. Paste the printed `Particle::ops()` line into the host's route file, where the output says.
4. Write the handler body and fill in the Data classes' fields.
5. Run the doctor loop: `php artisan splicewire:beam:generate:assets`, then `php artisan splicewire:beam:doctor`, until
   the doctor exits 0 and the generated files stop changing.
