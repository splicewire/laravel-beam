---
name: beam-make-workflow
description: Add a beam-workflows definition (the key-constant class, its blueprint, and guard and effect handlers) to a host. Use when a record needs states and transitions managed by a workflow.
---

# Make a workflow

1. Generate it. Never write the workflow class or its handlers by hand:

   ```
   php artisan splicewire:beam:make:workflow ListingReviewWorkflow --no-interaction
   ```

   It writes the workflow class (its constants and `blueprint()`) and a guard and an effect handler. It warns, and does
   not fail, when `splicewire/laravel-beam-workflows` is not installed yet.
2. Read the exit code. The generator lints every file it wrote and exits 1 on a finding. Do not pass `--no-verify`.
3. Paste the three printed snippets where the output says: the provider's catalog registrations, the registrar's
   type-to-lineage binding, and the model's `WorkflowManaged` wiring. Each uses the emitted constants, so the workflow
   key is written once. The generator does not edit those files.
4. Write the guard and effect bodies.
5. Run the doctor loop: `php artisan splicewire:beam:generate:assets`, then `php artisan splicewire:beam:doctor`, until
   the doctor exits 0 and the generated files stop changing.
