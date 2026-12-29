# data-intelligence-cms

Drupal 11.5: the document catalogue, editorial workflow, users, and the decision about who may see what.

Start it through `data-intelligence-infrastructure`. It needs MariaDB and the variables in [.env.example](.env.example).

## Layout

| Path | Contents |
|---|---|
| `config/sync` | Exported configuration, the source of truth for types, fields, roles and workflow |
| `web/modules/custom/nuruiq_core` | Access grants, processing status, reference data, health check |
| `web/modules/custom/nuruiq_ingestion` | Outbox, signed requests to the engine, retries, and the page **Content → Processing** |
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
| Reviewer | Approve or request changes; cannot edit; sees restricted and unpublished content |
| Editor | Edit everything, publish, archive, restore, process a document again; cannot approve |
| Administrator | Everything |
| Public | Read published public content |

Changing anything published starts a new draft, which goes through review while the old version stays online. So does reverting to an old revision. The rule applies whenever a node is saved: whatever claims to be approved or published but was not reviewed becomes a draft.

**Content → Processing** shows these three roles how far the engine is with each document that they may see, and why one failed or needs a review.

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
