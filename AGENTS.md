# CMS

- Change configuration in the UI or with `dr`, then export it. Do not write `config/sync` files by hand, and read the diff: export includes every unexported change.
- `dr`, not `drush`. Its exit code is 0 even when Drupal cannot boot; check the output.
- Commands are invokable classes in `src/Command` with `#[AsCommand]`. Hooks are methods with `#[Hook]` in `src/Hook`. Inject dependencies; use `\Drupal::` only where injection is impossible, and say why.
- Do not inject anything that needs `node.grant_storage` into `NuruiqCoreHooks`: circular reference.
- Never save a node to record processing status. Use `ProcessingStatusRepository`.
- After changing `DocumentGrants`, existing sites need a rebuild: add a deploy hook, and extend `DocumentAccessTest` for direct access and listings.
- After enabling or removing a module, update the list in `ExportedConfigTestBase`; a test checks it.
- No slow work and no calls to other services during a web request. Use a queue.
- `composer.json` lifts `masterminds/html5` above the version that `drupal/core-recommended` pins, because of security advisories of 2026-12-28. Remove the line once a Drupal release has a fixed version.
- Tests run on what is in the image. Rebuild first.
