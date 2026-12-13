# Replace oxlint-tsgolint with tsrs and add a type-aware lint target

## Intent

Get Oxlint's type-aware rules into the lint gate. `oxlint-tsgolint` is declared (`pnpm-workspace.yaml`, root `package.json`) but never used: no `options.typeAware`, no `--type-aware` flag, no target. The earlier uikit plan left type-aware out because it found one real `no-floating-promises` bug that the gate could not catch. `tsrs` (Rust port of TypeScript, Oxc) is the backend Oxlint 1.92+ uses automatically when installed, with the same flags and config, reportedly up to 5x faster and about 70% less memory.

## Goals

- `tsrs` replaces `oxlint-tsgolint` as the type-aware backend.
- A cached `lint-types` Nx target runs `oxlint --type-aware` on the TypeScript projects and is part of the lint gate.

## Non-goals

- Type-aware linting for Foundation, the plugins or `libs/uikit-tokens`.
- tsconfig cleanups. Files outside a tsconfig (`libs/ui/vitest.config.ts`, `themes/hyperpress-uikit/tests/`, all of `libs/uikit-tokens`) are linted in an inferred program, which is less precise but works.
- `--type-check`: the existing `typecheck` targets (tsc) cover it, and tsrs only checks the files Oxlint lints.

## Anti-goals

- Slowing or adding noise to `lint-js` (it stays as is).
- Keeping both backends installed.

## Constraints

- Oxlint is 1.97.0 (supports tsrs); TypeScript is 7.0.2; both tsconfigs are TS7-clean.
- `@nx/oxlint:lint` accepts `args`, passed straight to oxlint.
- `minimumReleaseAgeStrict: true` may block a fresh `tsrs` release; an exclude entry may be needed.
- `oxlint` lists `oxlint-tsgolint` as a peer dependency; confirm it is optional.

## Approaches

- **A. Global `options.typeAware: true`.** Smallest change, but every project pays the cost and Foundation's legacy JS gets new noise; the option is root-only, so no per-project scoping. Rejected.
- **B. Separate `lint-types` target on the TS projects (chosen).** Keeps `lint-js` fast and quiet, matches the earlier plan's suggestion.
- **C. Swap only.** Does not meet the goal. Rejected.

## Design

1. Replace `oxlint-tsgolint` with `tsrs` (pinned) in the `pnpm-workspace.yaml` catalog and root `package.json`.
2. Add `lint-types` to `libs/ui` and `themes/hyperpress-uikit` `project.json`: executor `@nx/oxlint:lint`, `args: ["--type-aware"]`, default project-root file patterns (so `themes/hyperpress-uikit/bin/*.mjs` is covered), cached, inputs including the `@hyper/ui` sources.
3. Add `lint-types` to the lint gate command in `AGENTS.md`.
4. Update the earlier plan (`2026-10-16-uikit-stages-5-7-plugin-lint-package.md`) and verdict (`audit/2026-10-16-uikit-nx-oxc-verdict.md`) that say type-aware is out of the gate, and add a plan for this work.

## Verification

`nx run-many -t lint-types` passes with tsrs; a seeded floating promise is still caught; it is faster than a tsgolint run; a fresh `pnpm install` succeeds.

## Left to the builder

The pinned `tsrs` version, the release-age exclude entry, and the exact cache inputs.
