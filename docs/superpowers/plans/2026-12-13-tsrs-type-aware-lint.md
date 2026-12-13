# tsrs type-aware lint Implementation Plan

> **STATUS: ✅ COMPLETED** (2026-12-13). `lint-types` added to `@hyper/ui` and `@hyper/press-uikit` with tsrs 7.1.0-rc.4 replacing oxlint-tsgolint; gate (lint-js, lint-types, lint-css, test, typecheck: 15 tasks) and `pnpm fmt:check` pass. Commits: e75dc224 (swap) and the `lint-types` commit that follows it.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace `oxlint-tsgolint` with `tsrs` as Oxlint's type-aware backend and add a cached `lint-types` Nx target to the lint gate.

**Architecture:** Oxlint 1.97.0 automatically uses `tsrs` (its `tsrs-lint` bin) when the package is installed, so the swap is a dependency change. A new `lint-types` target on the two TypeScript projects runs `oxlint --type-aware` through the `@nx/oxlint:lint` executor's `args` option. `lint-js` is unchanged.

**Tech Stack:** pnpm catalog, Nx 24.1.1 with `@nx/oxlint`, Oxlint 1.97.0, tsrs, TypeScript 7.0.2.

**Spec:** `docs/superpowers/specs/2026-12-13-tsrs-type-aware-lint-design.md`

## Global Constraints

- pnpm only; shared versions pinned in the default `catalog:` of `pnpm-workspace.yaml`, referenced as `"catalog:"`.
- Load Node first in every shell: `source ~/.nvm/nvm.sh && nvm use && export PATH="$HOME/.local/share/pnpm/bin:$PATH"`.
- `minimumReleaseAgeStrict: true` is set; `oxlint-tsgolint` is an optional peer of `oxlint`.
- Target names stay distinct: `lint-types` must not collide with `lint-js`, `lint-css`, `lint-php`, `lint`.
- Cached targets declare their `inputs`; `lint-types` has no outputs.
- Type-aware scope is `libs/ui` (`@hyper/ui`) and `themes/hyperpress-uikit` (`@hyper/press-uikit`) only. Not Foundation, plugins or `libs/uikit-tokens`.
- No `--type-check`; the existing `typecheck` targets cover it.
- Do not commit `.env*` files. Commit with explicit paths: `git add <paths>` then `git commit -m "..." -- <paths>`.

## Review Focus

- A freshly published `tsrs` release is blocked by `minimumReleaseAgeStrict`: pick a version that installs, or add an exclude entry (Task 1).
- Files outside any tsconfig (`libs/ui/vitest.config.ts`, `themes/hyperpress-uikit/tests/`) are linted in an inferred program and must not fail the run (Task 2).
- A change in `@hyper/ui` sources must invalidate the cached `lint-types` of `@hyper/press-uikit` (Task 2).
- `.mjs` files with no tsconfig (`themes/hyperpress-uikit/bin/*.mjs`) must still be type-aware linted: a seeded floating promise there is reported (Task 2).
- Type-aware rules may report existing code that the gate would then fail on: fix real findings, do not weaken the rule (Task 2).

---

### Task 1: Swap oxlint-tsgolint for tsrs

**Files:**

- Modify: `pnpm-workspace.yaml` (catalog, `oxlint-tsgolint: 7.0.2009` at line 21; maybe a release-age exclude)
- Modify: `package.json` (root devDependency `oxlint-tsgolint`)
- Modify: `pnpm-lock.yaml` (via pnpm)

**Interfaces:**

- Produces: `tsrs` installed with `node_modules/.bin/tsrs-lint`; `oxlint-tsgolint` absent. Task 2 relies on `pnpm exec oxlint --type-aware` using tsrs.

- [x] **Step 1: Record the tsgolint baseline.** Run `time pnpm exec oxlint --type-aware libs/ui themes/hyperpress-uikit` and note the wall time and the diagnostics (count and rules). Save both in the task notes for Step 6.

- [x] **Step 2: Replace the catalog entry.** In `pnpm-workspace.yaml` replace `oxlint-tsgolint: 7.0.2009` with `tsrs: <version>`, keeping alphabetical order (after `stylelint-config-standard-scss`, before `typescript`). Version: the newest `tsrs` that `pnpm install` accepts. Latest is `7.1.0-rc.4` (published 2026-12-12); if the release-age check blocks it, use `7.1.0-rc.2` (2026-12-08) or add it to `minimumReleaseAgeExclude`. Replace `"oxlint-tsgolint": "catalog:"` with `"tsrs": "catalog:"` in the root `package.json` devDependencies, alphabetical.

- [x] **Step 3: Install.** Run `pnpm install`. Expected: exit 0, no unmet-peer error for `oxlint-tsgolint` (it is an optional peer).

- [x] **Step 4: Confirm the backend.** Run `ls node_modules/.bin | grep -E 'tsgolint|tsrs'`. Expected: `tsrs` and `tsrs-lint` listed, no `tsgolint`.

- [x] **Step 5: Run existing lint.** Run `pnpm exec nx run-many -t lint-js`. Expected: exit 0, as before the swap.

- [x] **Step 6: Run type-aware by hand.** Run `time pnpm exec oxlint --type-aware libs/ui themes/hyperpress-uikit`. Expected: runs without a backend-not-found error, with diagnostics matching Step 1 (same rules and files; message text may differ for printed types). Note the time against the baseline.

- [x] **Step 7: Commit.**

```bash
git add pnpm-workspace.yaml package.json pnpm-lock.yaml docs/superpowers/plans/2026-12-13-tsrs-type-aware-lint.md
git commit -m "build(deps): replace oxlint-tsgolint with tsrs" -- pnpm-workspace.yaml package.json pnpm-lock.yaml docs/superpowers/plans/2026-12-13-tsrs-type-aware-lint.md
```

### Task 2: Add the `lint-types` target and wire it into the gate

**Files:**

- Modify: `libs/ui/project.json`
- Modify: `themes/hyperpress-uikit/project.json`
- Modify: `AGENTS.md` (lines 33 and 37: cached target list and the lint gate command)
- Modify: `docs/superpowers/plans/2026-10-16-uikit-stages-5-7-plugin-lint-package.md` (lines 97, 200, 405)
- Modify: `docs/superpowers/audit/2026-10-16-uikit-nx-oxc-verdict.md` (line 113)
- Modify: `docs/superpowers/plans/2026-12-13-tsrs-type-aware-lint.md` (checkboxes, banner)

**Interfaces:**

- Consumes: Task 1's tsrs backend.
- Produces: Nx target `lint-types` on `@hyper/ui` and `@hyper/press-uikit`.

- [x] **Step 1: Seed a failing case.** Create `themes/hyperpress-uikit/bin/seed-floating.mjs` containing `async function seed() {}\nseed();` (a floating promise).

- [x] **Step 2: Run the missing target.** Run `pnpm exec nx lint-types @hyper/press-uikit`. Expected: FAIL with "Cannot find configuration for task".

- [x] **Step 3: Add `lint-types` to both `project.json` files.** Target shape for each project:

```json
"lint-types": {
  "executor": "@nx/oxlint:lint",
  "options": { "args": ["--type-aware"] },
  "cache": true,
  "inputs": [
    "default",
    "^default",
    "{workspaceRoot}/.oxlintrc.json",
    "{workspaceRoot}/pnpm-lock.yaml"
  ]
}
```

Keep the default `lintFilePatterns` (project root). If the executor does not pass `--type-aware` through, fall back to `nx:run-commands` with `pnpm exec oxlint --type-aware <project root>` and the same `inputs`.

- [x] **Step 4: Verify it catches the seeded case.** Run `pnpm exec nx lint-types @hyper/press-uikit`. Expected: FAIL, reporting `typescript/no-floating-promises` in `bin/seed-floating.mjs`. If the rule does not fire, add `"typescript/no-floating-promises": "error"` to `.oxlintrc.json` `rules` and rerun.

- [x] **Step 5: Remove the seed and run the clean gate.** Delete `themes/hyperpress-uikit/bin/seed-floating.mjs`. Run `pnpm exec nx run-many -t lint-types`. Expected: exit 0. Fix real findings in the code; do not weaken a rule. Files outside tsconfig (`libs/ui/vitest.config.ts`, `themes/hyperpress-uikit/tests/`) must not error.

- [x] **Step 6: Verify caching and invalidation.** Run the same command again: expected "existing outputs match the cache". Then append a comment line to `libs/ui/src/index.ts`, run `pnpm exec nx run-many -t lint-types`: expected both projects rerun (the theme depends on `@hyper/ui` through `^default`). Revert the comment and rerun to confirm a clean pass.

- [x] **Step 7: Update `AGENTS.md`.** Add `lint-types` to the cached target list (line 33) and to the lint target list (line 37): "`lint-types` (type-aware Oxlint through tsrs on `libs/ui` and the uikit theme)". Change the gate command to `nx run-many -t lint-js lint-css lint-php lint lint-types`.

- [x] **Step 8: Update the earlier docs.** In the uikit stages 5-7 plan (lines 97, 200, 405) and the verdict (line 113), replace the statements that type-aware is out of the gate with a note that `lint-types` now covers it (see this plan). Add an "Outcome / execution notes" entry to the stages plan.

- [x] **Step 9: Run the full gate and format check.** Run `pnpm exec nx run-many -t lint-js lint-css lint-types` and `pnpm fmt:check`. Expected: both exit 0 (`lint-php` and `lint` need Docker and are unaffected).

- [x] **Step 10: Tick the boxes, add the banner, commit.** Tick all boxes in this plan, add the `STATUS: COMPLETED` banner with the date and commit range, then:

```bash
git add libs/ui/project.json themes/hyperpress-uikit/project.json AGENTS.md docs/superpowers/plans/2026-10-16-uikit-stages-5-7-plugin-lint-package.md docs/superpowers/audit/2026-10-16-uikit-nx-oxc-verdict.md docs/superpowers/plans/2026-12-13-tsrs-type-aware-lint.md
git commit -m "feat(lint): add type-aware lint-types target" -- libs/ui/project.json themes/hyperpress-uikit/project.json AGENTS.md docs/superpowers/plans/2026-10-16-uikit-stages-5-7-plugin-lint-package.md docs/superpowers/audit/2026-10-16-uikit-nx-oxc-verdict.md docs/superpowers/plans/2026-12-13-tsrs-type-aware-lint.md
```

(Add any source files fixed in Step 5 and `.oxlintrc.json` if changed to both lists.)

## Outcome / execution notes

- `tsrs` 7.1.0-rc.4 installed under `minimumReleaseAgeStrict` with no exclude entry; owner approved the release candidate.
- Baseline (tsgolint) and tsrs reported the same single finding, `typescript/require-array-sort-compare` at `themes/hyperpress-uikit/bin/package.mjs:56`, which would have failed the new gate. Fixed with an explicit code-unit comparator, so the sort order and the zip bytes are unchanged (`nx test @hyper/press-uikit` passes). `oxlint --type-aware` took 0.225 s with tsrs against 0.334 s with tsgolint on the two projects.
- The seeded floating promise in `bin/seed-floating.mjs` was reported as `typescript/no-floating-promises`, so `.oxlintrc.json` needed no change. A change to `libs/ui/src/index.ts` reran `lint-types` for both projects; reverting it restored 2/2 cache hits.

- Final-review fix: the first version listed `externalDependencies: ["oxlint", "tsrs"]`, which limits npm hashing to those two packages, so a bump of a package whose `.d.ts` files the type-aware rules read (`vite`, `uikit`, `vitest`) could leave a stale cached pass. RED: appending a newline to `pnpm-lock.yaml` left `lint-types` at 2/2 cache hits. Fix: `{workspaceRoot}/pnpm-lock.yaml` replaces `externalDependencies` in both targets. GREEN: the same change now gives 0/2 hits, and reverting it restores 2/2.
- Corrections to the notes above: the `package.mjs` comparator keeps the code-unit order of the sorted `missing` list, which only feeds an error message and not the zip bytes. The commits are e75dc224 (swap), 7ee53ea1 (`lint-types`) and the final-review fix that follows.

## Known follow-ups

- Type-aware coverage for Foundation, the plugins and `libs/uikit-tokens`.
- tsconfig `include` gaps (`libs/ui/vitest.config.ts`, `themes/hyperpress-uikit/tests/`, no tsconfig in `libs/uikit-tokens`).
- Move tsrs to a stable 7.1 release when published (currently a release candidate).
