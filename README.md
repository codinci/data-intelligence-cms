# data-intelligence-cms

Drupal 11.5: the document catalogue, editorial workflow, users, and the decision about who may see what.

Start it through `data-intelligence-infrastructure`. It needs MariaDB and the variables in [.env.example](.env.example).

## Layout

| Path | Contents |
|---|---|
| `config/sync` | Exported configuration, the source of truth for types, fields, roles and workflow |
| `web/modules/custom/nuruiq_core` | Access grants, processing status, reference data, health check |
| `web/modules/custom/nuruiq_ingestion` | Outbox, signed requests to the engine, retries, the page **Content → Processing**, and the figures of each document |
| `web/modules/custom/nuruiq_portal` | Signing in to the portal: prepares the client and the keys, tells who a reader is |
| `scripts/init-site.sh` | Installs an empty database or updates an existing site |
| `web/sites/default/settings.php` | Reads every environment-specific value from the environment |
| `vendor`, `web/core` | Installed by Composer in the image; not in Git |

## Workflow and roles

```text
Draft → Editorial Review → Approved → Published → Archived → (restore) Draft
```

| Role | Can |
|---|---|
| Researcher | Create, edit own content, submit for review |
| Reviewer | Approve or request changes, confirm or reject figures; cannot edit; sees restricted and unpublished content |
| Editor | Edit everything, publish, archive, restore, process a document again, confirm or reject figures; cannot approve |
| Administrator | Everything |
| Public | Read published public content |

Changing anything published starts a new draft, which goes through review while the old version stays online. So does reverting to an old revision. The rule applies whenever a node is saved: whatever claims to be approved or published but was not reviewed becomes a draft.

**Content → Processing** shows these three roles how far the engine is with each document that they may see, and why one failed or needs a review.

## Figures

The tab **Figures** of a published document lists what the engine found in it: value, unit, period, place, the original text, and what to check. An editor or reviewer confirms or rejects them. The decision counts here at once, and the worker passes it on. It is not taken while the document is being read, because the figures may change then. Another document that says something else is named, if the reader may see it. Only the document that was read last names it, until the other one is read again.

The page shows a copy of up to 2,000 figures. The engine stays the authority. Conflicts with other documents are as they were when the figures were fetched, and only name documents that the user may see.

## Signing in to the portal

People use the same account there. The portal sends them here for the password and gets a token that can only read. The decision and the endpoints are in the `nuruiq` repository: `docs/adr/0009-signing-in.md` and `docs/api-contracts.md`.

`dr nuruiq:portal` prepares it, and `init-site.sh` runs that at each start. The address and the secret of the portal come from the environment, so its client is not in `config/sync`. The user with the ID 1 has no rights beyond its role Administrator.

## Common tasks

Run these from `data-intelligence-infrastructure`.

```sh
docker compose exec cms dr user:login                # one-time sign-in link
docker compose exec cms dr config:export --yes       # after a change in the UI
docker compose exec cms dr config:status             # differences from config/sync
docker compose exec cms dr cache:rebuild             # after changing hooks or services
docker compose exec cms dr nuruiq:ingest:retry       # try failed documents and removals again
docker compose build cms-init                        # before running tests
```

Drush 15 extends Drupal's own `dr` command. The `drush` command no longer works.

To add a dependency, run Composer in a container, then rebuild the image:

```sh
docker run --rm -v "$PWD:/app" -w /app composer:2.11.4 composer require drupal/example --no-install --ignore-platform-req=ext-gd
```

## Tests

```sh
docker run --rm nuruiq/cms:dev phpcs
docker run --rm nuruiq/cms:dev phpstan analyse --no-progress --memory-limit=1G
docker run --rm nuruiq/cms:dev phpunit
```

## Licence

MIT, for the code in this repository. Drupal itself is GPL-2.0-or-later and is downloaded by Composer, not included here. If you distribute the two together, for example as a container image, the GPL applies to the combined work; MIT permits that.
