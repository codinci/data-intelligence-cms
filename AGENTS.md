# CMS

- Change configuration in the UI or with `dr`, then export it. Do not write `config/sync` files by hand, and read the diff: export includes every unexported change.
- `dr`, not `drush`. Its exit code is 0 even when Drupal cannot boot; check the output.
- Commands are invokable classes in `src/Command` with `#[AsCommand]`. Hooks are methods with `#[Hook]` in `src/Hook`. Inject dependencies; use `\Drupal::` only where injection is impossible, and say why.
- Do not inject anything that needs `node.grant_storage` into `NuruiqCoreHooks`: circular reference.
- Never save a node to record processing status. Use `ProcessingStatusRepository`.
- After changing `DocumentGrants`, existing sites need a rebuild: add a deploy hook, and extend `DocumentAccessTest` for direct access and listings.
- After enabling or removing a module, update the list in `ExportedConfigTestBase`; a test checks it.
- No slow work and no calls to other services during a web request. Write to the outbox; `Dispatcher` does the rest in the worker.
- `Outbox::advance()` must stay conditional on the token, or an old answer hides a new publication or a retry.
- A row leaves the outbox only when the engine has confirmed the removal. Never delete one for another reason: the engine would keep a document that nobody may see.
- Code cannot publish changed content in one save: `ReviewHooks::nodePresave()` makes it a draft. Go through `draft`, `approved` and `published`, as `publishChanges()` in the tests does. Keep the rule there, not in single forms: core has many ways to save a node without validating it.
- `tests/fixtures/signature_vector.json` in `nuruiq_ingestion` is identical in the engine repository. Change both, with the contract.
- `tests/fixtures/reader_vector.json` in `nuruiq_portal` is identical there too. `ReaderPass::restricted()` must say the same as `DocumentGrants`.
- A token of the portal only reads. Add no permission to the scopes that changes anything.
- `composer.json` lifts `masterminds/html5` above the version that `drupal/core-recommended` pins, because of security advisories of 2026-12-28. Remove the line once a Drupal release has a fixed version.
- Tests run on what is in the image. Rebuild first.
