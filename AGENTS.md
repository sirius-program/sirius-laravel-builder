# Sirius Laravel Builder working rules

## Scope and workflow

- Follow `../sirius-laravel-builder-docs/IMPLEMENTATION_PLAN.md`. Implement only the phase(s) the owner requests. Phase 0 establishes the baseline; it does not implement `make:crud`.
- Keep docs in English. Update feature documentation, both relevant READMEs, and the implementation evidence log after every phase. Keep this package's README minimal and point usage readers to the docs.
- Run `composer test` in every changed project after each phase, including docs-only changes. Also run affected browser tests and asset builds when UI changes. Record actual results; never mark blocked or unexecuted checks as passed.
- Read applicable skills and existing conventions. The Sirius UI skill installation and UI dependency integration are Phase 1 tasks.
- Preserve user changes. Do not modify vendor files, unrelated routes, existing consumer models, factories, or policies without explicit scope.

## Architecture

- Use `Sirius\LaravelBuilder` under `src/`. Commands orchestrate; Discovery discovers; Schema reads metadata; Definitions hold typed data; Inference suggests mappings; Generators render and write files.
- Definitions and Inference must be independent of commands, UI, database access, service-location, and filesystem access. Do not couple package source to concrete consumer `App` classes.
- Generated `App\Actions` classes own authorized, validated persistence and expose `handle()` as their only public business entry point (constructors excepted).
- Livewire components may read through scoped Eloquent queries but delegate mutations to actions. Blade views must not access the database.
- Generator execution must not write database records or alter schemas. Database writes in isolated tests and generated actions are allowed.
- Add contracts only at meaningful replaceable boundaries. No speculative repository layer.
- Use strict types, typed parameters and returns, explicit names, and braces. Honor PHP 8.3 syntax. Type inherited framework hooks using their documented signatures/PHPDoc where needed.

## Tests and compatibility

- Run architecture checks before feature work. Update architecture rules intentionally as the design evolves, not to suppress defects.
- `tests/Fixtures/Application` is a handwritten representative app, not output from a working generator. `tests/Fixtures/Package` supplies nonempty pure-layer examples. Extend checks to actual generated output when generation exists.
- Ordinary tests must use the isolated Testbench environment and SQLite memory connection, never application credentials or production databases. Opt-in real-engine schema tests follow the Environment file ownership rules below. Outbound HTTP is blocked unless explicitly faked.
- Test observable behavior with real database queries. Use negative witnesses for architectural constraints; do not rely on snapshots alone.
- Static guardrails cannot prove absence of all dynamic side effects. Retain behavioral action/component tests and code review.
- `composer test` runs Pint, Larastan/PHPStan, and all Pest suites. Use `composer test:arch`, `test:unit`, or `test:feature` for focused feedback, followed by the full gate.
- Run `php vendor/bin/pint --dirty --format agent` after PHP edits.
- Composer resolves against PHP 8.3. Pest 3 supports that baseline; the docs app retains its separate Pest 5 stack. Do not raise consumer runtime requirements to match a development tool.
- Keep `composer.lock` local for this library; compatibility runs resolve supported framework combinations independently. Record versions tested and do not claim the entire release matrix from one run.
- Minimum framework bounds track the agreed Sirius UI compatibility. Full UI/database/browser acceptance belongs to later phases.

- Phase 1 installs Sirius UI and its complete skill in both projects. The standalone Sirius installer owns `.agents/skills/sirius-ui-development`; refresh it after UI upgrades without also assigning that directory to Boost. See the docs `SETUP.md`.


## CSS formatting

- Apply these rules to authored CSS; do not hand-format vendor, dependency, or generated/minified assets.
- Put the opening brace after the selector, then start declarations on the next line. Never use one-line rule blocks.
- Put every declaration on its own line and the closing brace on its own line.
- Use four spaces per indentation level, including nested rules and media queries; never use tabs.
- Leave exactly one blank line between adjacent CSS rules, including rules nested inside at-rules.
- Group related rules into clearly named English section comments (for example, `/* Toast */` or `/* Card */`). Leave one blank line after each section comment.
- Keep selector order, specificity, declaration order, values, and responsive behavior intact during formatting-only refactors.
- Parse/check authored CSS after edits and run the frontend build and affected browser checks when available.

## Environment file ownership

- Only the owner may create or edit `.env` files, including `.env.database`, `.env.testing`, and other environment-specific variants. AI agents must never write, overwrite, copy into, or delete these files, directly or through installers/scripts.
- Document required variables and ask the owner to configure them manually. Never print credentials or copy them into logs, documentation, tests, or committed files.
- Pause work dependent on missing local database configuration until the owner confirms it is ready. Do not substitute application credentials.
- Ordinary package tests continue using isolated Testbench with SQLite memory. Explicit Phase 3 engine tests may use only owner-configured disposable local test databases or ephemeral CI service databases, through dedicated `BUILDER_TEST_*` variables. Never use a consumer application's database; never drop an entire database. Cleanup is limited to artifacts created by that test run.

## Explicit database matrix tests

- Without `BUILDER_TEST_DRIVER`, ordinary `composer test` remains SQLite-only. An explicit process/CI selector (`sqlite`, `mysql`, `mariadb`, `pgsql`) authorizes the full test gate on that disposable test connection and adds its schema acceptance tests.
- Feature tests must actually use the selected connection; changing only CI environment values is insufficient. SQLite-specific behavior tests may use a separate explicitly named SQLite connection.
- Each feature test uses a unique table prefix on external engines; cleanup is confined to that prefix. Continue using only owner-configured `BUILDER_TEST_*` credentials, never application credentials, and never edit environment files.


## Tester project verification

The owner runs all tests and manual verification in `sirius-laravel-builder-tester`. Do not run its test suite, browser checks, or manual smoke tests. Run package and documentation checks in their respective projects.

## Generated Sirius UI components

- Prefer the installed Sirius UI component for every supported interaction and respect its configured Blade namespace. Use Input for single-line strings, Textarea for plain text, Richtext for formatted text, Currency for money, Phone for phone numbers, and Datetime Picker for date, time, datetime and timestamp.
- Offer Checkbox (default), Switch and Yes/No Radio for booleans. Offer Select (default) or Radio for enums. Endpoint-backed choices use Select. Presentation must preserve canonical values, Livewire validation, field labels and error keys.
- Use Sirius Card for panels, Dialog for modal forms and details, and the Sirius Livewire Table for lists. Row actions use accessible icon-only buttons or navigable links with a Sirius Tooltip. Use Sirius Button for commands and Sirius Link with Livewire navigation for internal page transitions.
- Confirm Delete and Permanent Delete with a Sirius Alert. Use an Alert for operation failures and warnings requiring attention, field-level errors for invalid input, and a Sirius Toast only after successful persistence. Keep authorization and transactions in the generated actions.

## Production runtime

- Install Builder in the application's Composer require-dev. Generated PHP, Blade, routes and translations must work with Builder removed. Generate only the validation and conversion methods needed by the selected fields, and use application translations under the sirius-crud group.
- Verify runtime dependency changes with the isolated `composer test:deployment` fixture. It generates using the wizard and boots a fresh process after a real Composer production installation.
