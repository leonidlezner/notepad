# Node test helper: one runner for the module tests, drivers as lintable files

Type: refactor of the test infrastructure (no test changes)
Priority: low

## Summary
Eleven PHPUnit classes run a pure frontend module under node (`DividerTest`, `EventsTest`, `FeedEntriesTest`, `OpenDocumentTest`, `PageLifecycleTest`, `PreferenceTest`, `ScrollMapTest`, `TreeModelTest`, `TreeOperationsTest`, `TreeSelectionTest`, `YoutubeIdTest`). Each carries its own copy of the node skip, of the `proc_open` spawn with the JSON transport, and its JavaScript driver as a nowdoc string that ESLint never sees and an editor shows as a plain string. The four large drivers (`OpenDocumentTest`, `TreeOperationsTest`, `PageLifecycleTest`, `FeedEntriesTest`) repeat the same harness code: reading the scenario from stdin, `plain`, `flush`, the scripted and deferred `api`, the confirm answers queue and the step loop (`call`, `await`, `resolve`, `advance`, `answers`). Move the plumbing into one PHP trait and one shared JS file, and each driver into its own `tests/js/*.mjs` file. No test is added, removed or reworded.

## Baseline (must be identical afterwards)
`vendor/bin/phpunit --filter 'DividerTest|EventsTest|FeedEntriesTest|OpenDocumentTest|PageLifecycleTest|PreferenceTest|ScrollMapTest|TreeModelTest|TreeOperationsTest|TreeSelectionTest|YoutubeIdTest' --no-coverage` -> **OK (500 tests, 2412 assertions)**. After the refactor the test count and the assertion count must be the same (the trait must not add assertions; `assertSame(0, $exit, ...)` of the spawn is one of the existing assertions per scenario: keep it, so the count stays exact, or compute the new count and explain every difference in the report).

## Design (agreed)
- PHP: `tests/RunsNode.php`, a trait in `Notebook\Tests`. Method `node(string $driver, mixed $input = null): mixed`: skips the test with the existing message (`node is not installed`) when node is missing (one cached `command -v node` check per process), spawns `node <repo>/tests/js/<driver>`, writes `json_encode($input, JSON_THROW_ON_ERROR)` to stdin, asserts exit code 0 with the message `node failed: <stderr>`, returns `json_decode(stdout, true, 512, JSON_THROW_ON_ERROR)`. The class keeps its own `scenario()` / `call()` mapping from test arguments to the JSON input; only transport, skip and spawn move.
- JS: `tests/js/harness.mjs` exports the parts that are really identical across the drivers: `readScenario()` (reads stdin, parses JSON), `plain(value)`, `flush()`, `scriptedApi({ routes, log })` (consumes the route lists in order, the last repeats, unknown routes answer 599, `defer: true` holds the answer until a `resolve` step), `confirmQueue(answers)`, and `runSteps({ steps, handlers })` (the loop over `call`, `await` / `name`, `resolve`, `advance`, `answers` and the module-specific step kinds supplied as handlers, with the existing `{ error }` result for a thrown step). Module-specific fakes (editor, doc, drafts, ui, model, selection spies, the clock) stay in the driver. Where two drivers differ in a detail, keep each driver's exact behavior (parameters, not unification).
- One driver per class in `tests/js/<name>.mjs` (`open-document.mjs`, `tree-operations.mjs`, `page-lifecycle.mjs`, `feed-entries.mjs`, `divider.mjs`, `preference.mjs`, `tree-model.mjs`, `tree-selection.mjs`, `scroll-map.mjs`, `youtube-id.mjs`, `events.mjs`), importing the module under test with a relative path (`../../public/static/notes/js/...`). The `__MODULE__` placeholders and the `str_replace` of module URLs disappear. Classes that run several different scripts (`TreeModelTest` has two drivers, `EventsTest` passes a script body) get one file per script or a driver that takes the script name in its input.
- Lint: `tools/lint/package.json` `lint` script also lints `tests/js` with node globals (a second config block in `tools/lint/eslint.config.js` for `tests/js/**` using `globals.node`, no browser globals); `composer check` already runs this script.
- Docs: `docs/development.md` (the "Pure JavaScript has node unit tests" bullet) describes the trait, the drivers folder and how to add a module test; `AGENTS.md` mentions where the drivers live only if it already describes node tests (check; do not add new prose otherwise).

## Scope
In: `tests/RunsNode.php`, `tests/js/`, the eleven test classes (plumbing only), the ESLint config and script, `docs/development.md`.
Out: any change to a test's expectation, name, fixture or order; any change to application code; switching to `node --test`; the UI tests (`tests/Ui/`).

## Verification (all required, report each)
1. The baseline command above -> the same test and assertion counts, all green.
2. The tests still fail when the module is broken: for three different modules (a small one, a large one with deferred answers such as `open-document.js` and one of `tree-model.js` / `preference.js`) make a temporary one-line change to the module (for example invert a condition), run that class, confirm it fails, then restore the module (`git diff` must show no change under `public/`).
3. Skip behavior: run one class with a fake node missing from `PATH` (for example `PATH=/usr/bin:/bin` only if node is not there, or a temporary empty directory first on `PATH` for the spawn) and confirm the tests are reported as skipped with the same message, not as errors.
4. `composer lint:js` and the whole `composer check` pass; ESLint now reports on `tests/js` (introduce and then remove a deliberate unused variable in one driver to see the report).
5. Line count before and after for the eleven classes (`wc -l`) in the report.

## Process
The `tester` subagent does the work from this brief (it never edits application code). I review the result, run the baseline and `composer check`, and commit and merge only when asked.

## Open questions
None.
