# ITSM Migrator (`itsmmigrator`)

A GLPI 11 plugin that brings data from an external ITSM tool into GLPI, with GLPI staying the single source of truth. It is part of **Berkah Suite for GLPI**.

- **Freshservice (API v2):** a one-time import of the history, before Freshservice is taken down.
- **ManageEngine ServiceDesk Plus on-premises (REST API v3):** an initial import plus a weekly delta sync. *Not built yet (M4).*

Status: release candidate `0.1.0-rc44`. See `CHANGELOG.md` for what each build contains and for the open items.

## What it guarantees

| Rule | How |
|---|---|
| The source is read-only | Only GET calls. The API key is read from the encrypted source row, never from a CLI option, an environment variable or a file. |
| One target entity per source | Everything the plugin creates goes into that entity with `is_recursive = 0`. Nothing lands in the root entity. A ticket that a business rule moves is put back. |
| Never a duplicate | A mapping table (`source`, `src_type`, `src_id`) is written right after every `add()`; children (followups, tasks, documents) are mapped one by one; there are natural-key fallbacks; one global lock for CLI, web and cron. |
| Existing users are matched, never changed | E-mail (all addresses, alias domains second), then login, then the directory, then a local user only with `--create-missing-users`. Ambiguity is `needs_review`, never a guess. |
| Existing users are never sent to the LDAP import | GLPI's import call re-activates an inactive user. The lookup searches read-only and imports only a person who is not yet a GLPI user. A **dry run never imports**; a directory that cannot be bound or searched is switched off for the run and its warnings (which carry base DNs and e-mail addresses) are swallowed, not logged and not shown. |
| Existing groups and categories are matched | What the target entity can already see (its own rows plus recursive rows of ancestor entities), nearest entity first. |
| A delta, not a re-read | The source keeps a **watermark**: the newest `updated_at` of the last complete, successful run. The next run reads from the watermark minus 2 hours. It moves only after a real run that read the whole ticket list (not a dry run, not `--limit`) and ended success or partial; a fetch error leaves it alone; it never moves back. `--full`, `--retry-failed` and `--recreate-missing` read everything; `--since` wins over all. |
| An early-phase scope | **Import only chosen ticket categories**: one path per line in the source form (`Hardware`, `Hardware > Laptop`; a path includes everything below it), or `--category="Hardware > Laptop"` (repeatable) on the CLI. Tickets of other categories are left out and get no map row, so widening the list later imports them; the category tree is created only for the chosen branches and their parents; a filtered run never moves the watermark. |
| Reading past the 30,000 ticket cap | Freshservice serves at most 30,000 tickets per list query. The adapter reads in **windows**: when the last servable page is full, the next window starts at the update time of the last ticket seen. Nothing is lost; the ticket(s) of the second where a window starts are read twice and the second read is a no-op. The watermark moves only after **all** windows are done. If more than 30,000 tickets share one second the reader moves one second on and says so (those tickets cannot be read). |
| Import in phases | Source option **Import tickets updated since** (`import_since`, a date; also in the source form) is the floor of a phase. Phase 1: set it to the newest period and run. A later, wider phase: lower the date and run with **Read everything** (`--full`): tickets already imported are skipped. A plain run after a phase is a delta from the watermark and never goes below the floor. |
| Knowledge base | Module `kb` (Freshservice solutions). Each folder becomes a GLPI KB category `Category > Folder`, matched by its full name among the KB categories the target entity can see, created in the target entity otherwise. Each **published** article becomes a KB article in the target entity, `is_recursive = 0`, visible in that entity only, with its author and dates; drafts only with `--include-drafts`. Articles of folders shown to end users become FAQ items. Attached files and inline pictures are copied into GLPI Documents and the pictures' links are pointed at them, so the articles still show them once Freshservice is gone; a picture that cannot be fetched keeps its source link and is counted (`pictures_kept_at_source`). An article with the same name in the same KB category is adopted, not created again. |
| Re-runnable | Resume (`in_progress`), `--retry-failed`, `--recreate-missing`. A second run with no source change changes nothing. |
| Tables survive uninstall | Dropping the maps would make a reinstall import everything again. Only `plugins:itsmmigrator:purge --confirm` drops them. |

## Install

```
cd <glpi>
php bin/console plugin:install itsmmigrator --force
php bin/console plugin:activate itsmmigrator
```

Never upgrade it from Setup > Plugins in the browser. GLPI 11 has no cron console command: the weekly task (`SdpSync`) is registered **switched off** until the SDP adapter exists, and would run with `php front/cron.php --force SdpSync`.

## Pages

| Page | Right | What it does |
|---|---|---|
| ICT Tools > ITSM Migrator > ITSM sources | plugin_itsmmigrator_config | The source list and the source form (the API key is a password field, never shown again). |
| ... > Runs | plugin_itsmmigrator_run | Start a run (a **dry run is ticked by default**), watch it, see which run holds the lock, release a **stale** lock, read the history. |
| ... > Needs review | plugin_itsmmigrator_run | Source users that could not be matched without guessing: pick the right GLPI user, or No GLPI user. Only the mapping is written, never the user row. |
| Ticket / Problem / Change > External references | _run or _config read | Every source the item came from: id, link back to it, how it got here, status, last change. Shown only when the item has references. |

A run from the browser takes the same global lock as the CLI and works in small batches (10 tickets, or 100 of the others, per request) so no request outlives the browser limit; its position lives in the server-side session, so the browser only holds the run id. Large first imports are still best run from the CLI.

## Screens

Screenshots of 0.1.0-rc38 on a GLPI 11.0.13 staging server, taken with synthetic demo data only (entity "Demo ITSM import", source "Freshservice (demo)"). The demo data was deleted afterwards. The images are in [docs/screens/](docs/screens/) and are not shipped in the plugin zip.

Not shown: a run while it is in progress, because Start contacts the real source. Problem and Change show the same External references tab as Ticket.

**1. ITSM sources.** One row per source, with the target entity that receives everything it imports. **+ Add** opens the form.

![ITSM sources list](docs/screens/01-sources.png)

**2. New source.** Adapter, base URL (https only), API key (stored encrypted, never shown again), an optional CA bundle for an internal CA (chosen from the PEM files in `files/_plugins/itsmmigrator/ca/`), the target entity, the ticket range (since / until, by last update or by creation day), approvals, a ticket category filter, the schedule and the active switch.

![New source form](docs/screens/02-source-new.png)

**3. Saved source.** The key shows as "Stored - leave blank to keep". **Show the categories of this source** reads the source's categories to fill the filter. **Delete permanently** removes the source only, never the data it imported.

![Saved source form](docs/screens/03-source.png)

**4. Runs.** The lock status sits at the top. Below it are the source, the modules, a limit per module, the date range and the options. **Dry run is ticked by default.** The service catalog panel creates inactive GLPI Forms. Run history shows the runner (web or cli), whether it was a dry run, the start and end times, the status and the counters per module.

![Runs page](docs/screens/04-runs.png)

**5. Needs review.** These are source users that match more than one GLPI user. The candidates are shown by login and name, never by e-mail. Pick one, or No GLPI user. Only the mapping is written.

![Needs review page](docs/screens/05-needs-review.png)

**6. Setup > ICT Tools > ITSM Migrator.** The installed version and the latest-release check, plus a link to the sources.

![ICT Tools settings section](docs/screens/06-ict-tools-settings.png)

**7. Profile > ITSM Migrator.** The two rights: Sources and settings, and Runs.

![Profile rights tab](docs/screens/07-profile-rights.png)

**8. Imported tickets.** Each one is an ordinary GLPI ticket in the target entity. Its title carries the source number, for example `[FS#4101]`, and it keeps the source's status, priority and dates.

![Imported tickets in the ticket list](docs/screens/08-imported-tickets.png)

**9. External references tab.** The tab appears only on items that were imported. It lists the source, the id in the source, a link back to the source, how the item got here, its status, its last change, and whether it is sync-owned.

![External references tab on a ticket](docs/screens/09-external-references.png)

**10. Imported knowledge base article (module `kb`).**
- The Freshservice folder becomes the KB category.
- A folder shown to all users makes the article FAQ.
- The article keeps the source's dates.
- Inline pictures and attachments are copied as GLPI Documents.
- The article is visible in the target entity only.

![Imported knowledge base article](docs/screens/10-kb-article.png)

## Commands

GLPI 11 only loads plugin commands named `plugins:<key>:<name>`, so these are **not** the `itsmmigrator:*` names of the specification.

| Command | What it does |
|---|---|
| `plugins:itsmmigrator:run` | Import or sync one source. **`--username=<glpi login>` is required** (the CLI has no session of its own; the user's profile decides which entities can be written to). |
| `plugins:itsmmigrator:verify` | Read-only consistency check. Exit code 0 = clean, 1 = something found. The gate before production. |
| `plugins:itsmmigrator:purge` | Drop the plugin tables, or one source's map rows (`--source=<id>`). Does nothing without `--confirm`. Migrated GLPI data is never deleted. |
| `plugins:itsmmigrator:import-catalog` | The source's service catalog becomes GLPI Forms: its categories become a Form category tree, each catalog item becomes one Form with its custom fields as questions. Every Form is created **inactive**; nothing shows in the service catalog until an administrator switches it on. Options: `--source=<id>`, `--dry-run`. |
| `plugins:itsmmigrator:import-assets` | Create assets from a CSV exported from a GLPI asset list. Options: `--file=<csv>` (keep it out of the repository), `--entity=<id>`, `--itemtype` (`NetworkEquipment` by default; also `Computer`, `Printer`, `Phone`, `Peripheral`, `Monitor`, or the system name of an Asset definition), `--dry-run`. |
| `plugins:itsmmigrator:link-assets` | Link imported monitoring (NMS) tickets to the GLPI asset named in them. When no asset is found, the ticket gets a private note instead; a later link replaces that note, never adds a second one. Options: `--source=<id>`, `--dry-run`. |
| `plugins:itsmmigrator:clean-bounces` | Shorten mail-bounce notices in imported tickets and notes; nothing is deleted. Options: `--entity=<id>`, `--backup=<json>` (receives the original bodies; required unless `--dry-run`; keep it out of the repository), `--dry-run`. New imports already clean bounces on the way in. |

Every command needs `--username=<glpi login>`.

`run` options: `--source`, `--modules` (users, groups, categories, kb, tickets), `--since`, `--full`, `--dry-run`, `--limit`, `--retry-failed`, `--recreate-missing`, `--force-unlock`, `--include-drafts` (knowledge base: also draft articles), `--create-missing-users`, `--activate-created-users`, `--fallback-user`, `--assign-profiles`, `--no-ldap-lookup`, `--ldap-directory` (search only this GLPI LDAP directory id; repeatable), `--email-alias` (`old.domain:new.domain`, treat both domains as the same person's; repeatable, this run only).

## Sources

Add a source under ICT Tools > ITSM Migrator: name, adapter, the Freshservice account (the word before `.freshservice.com`; for ServiceDesk Plus a host and a port), API key (a password field, never shown again; empty on update keeps the stored one), optional CA bundle for an internal CA (chosen from the PEM files in `files/_plugins/itsmmigrator/ca/`), **target entity**, schedule, active. Only one **active** source per adapter is supported (the map key has no source id).

## Rules this plugin follows that other suite plugins may also need

- **Creating tickets from CLI or cron:** `Ticket::add` silently drops `_users_id_*` and `_groups_id_*` when the session's active entity is not the ticket's entity (core `transformActorsInput()` skips assign actors unless `canAssign()`). Create the ticket first, then add `Ticket_User` and `Group_Ticket` rows and check each result.
- **Status and dates last:** write status, `date`, `date_mod`, `solvedate`, `closedate` with `$DB->update()` after the children exist, or GLPI recalculates them.
- **Notifications:** every write passes `_disablenotif`.
- **Strict MySQL:** no `TEXT` with a `DEFAULT`; never `''` into a `TIMESTAMP`; install runs on every upgrade.

## Tests

```
php tests/run_all.php            # offline, no GLPI, no database
php -c <php.ini> tools/staging_integration_m2.php   # STAGING ONLY: users, groups, categories, LDAP step, lock
php -c <php.ini> tools/staging_integration_m3.php   # STAGING ONLY: tickets and their children
php -c <php.ini> tools/staging_integration_m7.php   # STAGING ONLY: verify finds seeded defects
```

The offline suites need the `mbstring` extension. The staging tools create throwaway data named `itsmtest*` and remove it; never run them on production. `tests/` and `tools/` are not shipped in the zip.

## Documentation

The user manual is written by Copilot (hub §0 rule 9). The step-by-step deployment is `docs/runbook-v0.1.0-rc44.md`.

## Rights

| Right | Name in the profile |
|---|---|
| `plugin_itsmmigrator_config` | see **Administration > Profiles**, tab of this plugin |
| `plugin_itsmmigrator_run` | see **Administration > Profiles**, tab of this plugin |

Users only see rows of the entities they can access.

## Automatic actions

| Action | Default frequency |
|---|---|
| `SdpSync` | weekly |

They can be switched off or rescheduled in **Setup > Automatic actions**.

## Data it stores

`glpi_plugin_itsmmigrator_maps`, `glpi_plugin_itsmmigrator_runs`, `glpi_plugin_itsmmigrator_sources`.

**Uninstall keeps these tables.** It removes only the plugin's rights and its automatic action. The tables stay on purpose: without the map, a reinstall would import everything a second time. To drop them, run `plugins:itsmmigrator:purge --confirm` (all tables) or `--source=<id> --confirm` (one source's map rows). Migrated GLPI data (users, groups, categories, tickets, knowledge-base articles and categories, documents, Forms, assets) is never deleted by uninstall or by purge.

## Security

- Every form uses GLPI's CSRF token, and every page checks the plugin's rights and the user's entities.
- Secrets such as API keys are stored with GLPI's secured configuration, sent once and never shown again.
- Calls to outside services run only from automatic actions or an explicit button, with a timeout.
- Report a vulnerability privately as described in [SECURITY.md](SECURITY.md).

## Contributing

Rules for contributors: [CHARTER.md](CHARTER.md) and [AGENTS.md](AGENTS.md).

## Licence

GPL-3.0-or-later, author Teguh DHAMAR. See [LICENSE](LICENSE) and [NOTICE](NOTICE). To cite this plugin, see
[CITATION.cff](CITATION.cff).
