# Workflow Registration and Dispatch Plan (Stage 1)

## Constraint

GitHub only lists `workflow_dispatch` workflows that exist on the **default branch**.

## Safe Stage 1 procedure (after infrastructure approval)

1. Push infrastructure branch `ci/release-qualification-5.22.0` (not done until approved).
2. Register on `main` either the full `release-qualification.yml` or a thin dispatcher that points at `infra_ref`.
3. Dispatch with:
   - `infra_ref` = infrastructure branch or SHA
   - `library_ref` / `library_tree` = frozen library candidate
   - `clidev_ref` / `clidev_tree` = frozen cli-dev candidate
   - `run_windows` = **`false`** (Stage 1 default; Windows NOT YET QUALIFIED)
4. Treat green Stage 1 jobs as Linux qualification evidence only.

## Stage 2

After publication, optionally dispatch with `run_windows=true` on genuine Windows runners, or run `ci-windows.ps1` manually. Results feed the Windows compatibility backlog — they do not block Stage 1 publication retroactively.
