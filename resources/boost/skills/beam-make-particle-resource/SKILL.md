---
name: beam-make-particle-resource
description: Add a Beam particle resource (a #[ParticleResource] read Data class and its write DTO) to a host. Use when a new kind of record must be listed, read or written over HTTP, MCP or a framed screen.
---

# Make a particle resource

1. Generate it. Never write the attribute or its Data classes by hand:

   ```
   php artisan splicewire:beam:make:particle-resource ProjectData --model=Project --no-interaction
   ```

   - `--read-only` declares `input: false` and emits no write DTO.
   - `--key=` sets the registry key (default: the kebab-cased plural of the name).
   - `--label=` with an empty value keeps the resource addressable but not presented.
   - Without `--model` the resource is actor-owned stored particles; `--ownership=workspace|central` changes that.
2. Read the exit code. The generator checks what it wrote: it lints the files, then discovers, mounts and audits the
   read class. A non-zero exit is a finding about the emitted shape. Fix the cause and run it again with `--force`. Do
   not pass `--no-verify`.
3. Paste the printed `Particle::mount()` line into the host's route file. The generator does not edit route files.
4. Fill in the Data classes' fields. A field that must be clearable is typed `T|Optional|null` with no `= null`
   default.
5. Run the doctor loop: `php artisan splicewire:beam:generate:assets`, then `php artisan splicewire:beam:doctor`, until
   the doctor exits 0 and the generated files stop changing.
