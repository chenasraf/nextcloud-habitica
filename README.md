<!--
SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
SPDX-License-Identifier: CC0-1.0
-->

# Habitica Sync

Keep your Nextcloud Tasks and your [Habitica](https://habitica.com) To-Dos and Dailies in step, both
ways. Tick a task off in the Tasks app, on your phone over CalDAV or in Habitica, and the other side
follows — and Habitica hands out the experience and gold for it.

Habitica Sync is an independent project, not affiliated with or endorsed by HabitRPG, Inc., the
makers of Habitica.

![The Habitica Sync dashboard in Nextcloud](screenshots/dashboard-v1.1.0.png)

- [Features](#features)
- [Installation](#installation)
- [Getting started](#getting-started)
- [What syncs](#what-syncs)
- [Dailies](#dailies)
- [How quickly changes arrive](#how-quickly-changes-arrive)
- [Limitations](#limitations)
- [Development](#development)

## Features

- **Two-way sync** between the task lists you choose and your Habitica To-Dos: titles, notes,
  completion, due dates, reminders, priority, categories and subtasks.
- **Dailies ↔ repeating tasks**, if you turn them on: tick a repeating task in any task app and its
  Daily is scored; tick the Daily in Habitica and the task moves on to its next occurrence. See
  [Dailies](#dailies).
- **Several task lists.** Each synced list gets a Habitica tag of its own, so a To-Do lands in the
  right list, and retagging it in Habitica moves the task.
- **A first-sync review.** Before anything is written, see which tasks and To-Dos will be matched up
  by title and what will be created on each side.
- **Recent activity** on the Sync page: what was added, removed or moved, and the XP and gold each
  completed task earned — level-ups included.

  ![The Sync page with recent activity](screenshots/sync-v1.1.0.png)

- **Your rules for difficulty.** Choose how Nextcloud priorities translate to Habitica difficulty
  and back.
- **Due-time reminders.** Optionally have Habitica remind you at a task's due time when the task has
  no reminders of its own.
- **Your character** on the dashboard: health, experience, mana, gold, stats and your party's quest.
- **A setup guide** that walks a new user through connecting, choosing task lists and the first
  sync.

## Installation

Install **Habitica Sync** from the Nextcloud App Store (_Apps → Organization_), or download a
release from [GitHub](https://github.com/chenasraf/nextcloud-habitica/releases) and extract it into
your server's `apps/` folder.

The app requires:

- Nextcloud 29 or later, with the **Tasks** app (or any CalDAV client) to work with tasks.
- Background jobs running through **system cron**, so the periodic sync runs on time. AJAX or
  webcron only run jobs while someone is using the web interface.
- For changes made in Habitica to arrive within seconds, a server Habitica can reach over the
  internet. See [How quickly changes arrive](#how-quickly-changes-arrive).

## Getting started

1. Open **Habitica Sync** from the navigation bar and go to **Settings** at the bottom of its
   sidebar.
2. In Habitica, open **Settings → Site Data** (_API_ on older layouts) and copy your **User ID** and
   **API Token**. Paste them into the settings page and click **Connect**.
3. Under **Task lists**, switch on the lists you want to sync, or click **Create a Habitica task
   list** to start a fresh one. Mark one of them as **Default**: To-Dos created in Habitica without
   a list tag go there.
4. Open the **Sync** page. Click **Review the first sync** to see what will be matched and created,
   then **Start syncing**.

![Setting up Habitica Sync in Nextcloud](screenshots/setup-v1.1.0.png)

![Habitica Sync settings in Nextcloud](screenshots/settings-v1.1.0.png)

From then on, sync runs by itself. **Sync now** on the Sync page runs it on demand.

Disconnecting your account in the settings stops sync and removes the webhook the app registered.
Your tasks and To-Dos stay as they are on both sides.

## What syncs

Habitica **To-Dos** sync with the one-off tasks in your synced lists, and, if you turn them on,
**Dailies** with the repeating ones (see [Dailies](#dailies)). Habits and Rewards have no
counterpart in Nextcloud Tasks and are left alone.

| Nextcloud task          | Habitica To-Do                     | Notes                                                                                                                                                                              |
| ----------------------- | ---------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Title                   | Title                              |                                                                                                                                                                                    |
| Description             | Notes                              |                                                                                                                                                                                    |
| Completed               | Completed                          | Completing a task scores the To-Do, earning XP and gold. Reopening it undoes that.                                                                                                 |
| Due date                | Due date                           | Habitica's due date has no time, so only the day syncs. Changing the date in Habitica keeps the task's due time.                                                                   |
| Reminders               | Reminders                          | Each reminder syncs to one at the same moment.                                                                                                                                     |
| Priority                | Difficulty                         | Translated both ways through the table in your preferences.                                                                                                                        |
| Categories              | Tags                               | Matched by name. Missing tags are created in Habitica; tags the app created are removed once no To-Do uses them.                                                                   |
| First-level subtasks    | Checklist items                    | Each one is ticked off on its own.                                                                                                                                                 |
| Deeper subtasks         | An outline at the end of the notes | Habitica checklists don't nest, so the deeper levels appear as a `- [ ]` list after a `---` line. Edit them in Nextcloud: changes made to the outline in Habitica are overwritten. |
| The list the task is in | The list's tag                     | Moving a task to another synced list retags the To-Do, and the other way around.                                                                                                   |

When the same field changes on both sides between syncs, the most recent edit wins. Fields changed
on only one side are merged, so editing the title in Habitica and the due date in Nextcloud keeps
both.

Deleting an **open** task deletes its To-Do, and the other way around. Deleting a **completed** one
only stops syncing it: Habitica clears completed To-Dos after a while, and that shouldn't empty your
task lists.

## Dailies

Dailies sync once you switch on **Sync Dailies with repeating tasks** in the settings. A review
first shows what will be linked by title and created on each side, and nothing changes until you
confirm it. Turning it off again leaves both sides as they are.

- **Schedules** sync both ways and come out due on the same days. A repeat Habitica can't express —
  the last Friday of a month, only some months, several times a day, a series that ends — gives the
  Daily the nearest schedule, keeps your rule in Nextcloud as written, and says so once in the
  activity. Changing the schedule in Habitica rewrites the rule.
- **Ticking a repeating task** in any task app scores its Daily, at most once per Habitica day, so
  catching up on overdue occurrences can't earn rewards twice. Nextcloud Tasks, tasks.org,
  OpenTasks, jtx Board and Thunderbird each record a tick differently; all of them count.
- **Ticking a Daily in Habitica** moves the task on to its next occurrence. Unticking it the same
  day moves it back.
- **Habitica's day** starts when its daily reset runs, which happens when you open a Habitica app
  after your day start hour. Ticking the new day's occurrence before the reset has run waits for it,
  so it counts for the new day instead of the one before; ticking yesterday's counts right away. The
  app never runs the reset itself.
- **Missed Dailies**: after the reset, an occurrence you didn't tick moves on to the next one and
  the activity notes it. Both are settings; you can keep missed occurrences open instead.
- **Checklists** sync with the task's first-level subtasks, and the subtasks start unticked whenever
  the task moves on, like Habitica's fresh checklist each day.
- **Reminders** become Daily reminder times for a task due at a time of day, and come back as alarms
  relative to its due time. A task due on a date alone keeps its alarms to itself.
- **A series that ends** leaves its Daily due on no days instead of deleting it; moving the end
  later brings the schedule back.
- **Adding or removing a repeat** turns the task's To-Do into a Daily or back, carrying the title,
  notes, tags, difficulty and checklist over. Completed To-Dos are never converted.
- **Deleting** a Daily or its repeating task deletes the other, and moving the task to another
  synced list retags the Daily.

## How quickly changes arrive

- **Changes made in Nextcloud** reach Habitica right away.
- **Changes made in Habitica** arrive through a webhook the app registers on your account, within
  seconds. Habitica has to be able to reach your server for that: a server on a home network, behind
  NAT or a VPN can't receive webhooks. Background jobs build the webhook address from
  `overwrite.cli.url` in `config.php`, so set it to the public address of your Nextcloud.
- **Without a working webhook**, a background sync picks changes up about every 20 minutes. It also
  catches anything a webhook missed and registers the webhook again if it disappears. Habitica asks
  background tools to leave 30 seconds between requests, so this sync takes a few minutes per
  account and visits accounts one after another: on a server with many connected accounts, each one
  is visited less often.

The Sync page shows which of these applies to you.

## Limitations

- Habits and Rewards don't sync.
- Dailies can't express every repeat rule; see [Dailies](#dailies) for what happens then.
- Due dates sync as days, and times travel through reminders.
- Start dates, locations, links, attachments, progress and other task properties stay in Nextcloud.
- Subtasks below the first level are kept in the To-Do's notes, read-only on the Habitica side.
- Habitica limits how many requests an account can make in a short time, so the first sync of a
  large list can take a few minutes.
- The first sync matches existing tasks and To-Dos by title. Check the review before starting it if
  you have several with the same name.

## Development

### Makefile

| Command                 | What it does                                                                                                           |
| ----------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| `make` / `make build`   | Installs PHP and JS dependencies, then runs the JS build.                                                              |
| `make composer`         | Installs Composer dependencies, fetching a local `composer.phar` when Composer isn't installed.                        |
| `make pnpm`             | `pnpm install --frozen-lockfile`, then the build.                                                                      |
| `make clean`            | Removes `build/` artifacts.                                                                                            |
| `make distclean`        | `clean`, plus `vendor/` and `node_modules/`.                                                                           |
| `make refresh-autoload` | Regenerates Composer autoload files.                                                                                   |
| `make dist`             | Runs `make source` and `make appstore`.                                                                                |
| `make source`           | Builds a source tarball at `build/artifacts/source/habitica.tar.gz`.                                                   |
| `make appstore`         | Builds an App Store tarball at `build/artifacts/appstore/habitica.tar.gz`.                                             |
| `make test`             | Runs the PHP unit and integration tests against a local server checkout (`NEXTCLOUD_ROOT`).                            |
| `make test-docker`      | Runs the PHP tests inside a running Nextcloud container.                                                               |
| `make test-e2e`         | Runs the end-to-end sync test against a real Habitica account. See [End-to-end sync test](#end-to-end-sync-test).      |
| `make lint`             | Runs `make lint-ocp`, then ESLint and the PHP linter.                                                                  |
| `make lint-ocp`         | Checks every `OCP\…` symbol in `lib/` and `tests/` exists on the `min-version` in `appinfo/info.xml`.                  |
| `make lint-appinfo`     | Validates `appinfo/info.xml` against the App Store schema.                                                             |
| `make psalm`            | Runs Psalm over `lib/`, keeping its cache between runs.                                                                |
| `make php-cs-fixer`     | Fixes **staged** PHP files with PHP-CS-Fixer.                                                                          |
| `make format`           | Formats JS (`pnpm format`) and PHP (`composer run cs:fix`).                                                            |
| `make openapi`          | Regenerates `openapi.json`.                                                                                            |
| `make sign`             | Prints a base64 SHA-512 signature of the GitHub release tarball for the version in `version.txt`.                      |
| `make release`          | Uploads the signed release to the App Store. Needs `NEXTCLOUD_API_TOKEN` and `~/.nextcloud/certificates/habitica.key`. |

### pnpm scripts

| Script           | What it does                                                                   |
| ---------------- | ------------------------------------------------------------------------------ |
| `pnpm dev`       | `vite build --watch`: rebuilds `dist/` on every change for the dev server.     |
| `pnpm build`     | A full production build, type-checking as it goes.                             |
| `pnpm typecheck` | Type-checks `src/` with `vue-tsc` without building.                            |
| `pnpm lint`      | Lints `src/` with ESLint.                                                      |
| `pnpm format`    | Fixes ESLint issues, then runs Prettier on `src/` and `README.md`.             |
| `pnpm test`      | Runs Vitest in watch mode; `pnpm test:run` runs it once.                       |
| `pnpm gen`       | Generates files from the templates in `gen/`. See [Scaffolding](#scaffolding). |

### Scaffolding

```bash
pnpm gen <type> [name]
```

| Type          | Purpose                     | Output directory |
| ------------- | --------------------------- | ---------------- |
| `component`   | Vue single-file component   | `src/components` |
| `page`        | Vue page                    | `src/pages`      |
| `api`         | PHP controller              | `lib/Controller` |
| `service`     | PHP service class           | `lib/Service`    |
| `util`        | PHP helper                  | `lib/Util`       |
| `model`       | PHP entity                  | `lib/Db`         |
| `command`     | `occ` command               | `lib/Command`    |
| `task-queued` | Queued background job       | `lib/Cron`       |
| `task-timed`  | Timed background job        | `lib/Cron`       |
| `migration`   | Database migration, no name | `lib/Migration`  |

A migration is numbered one past the latest `Version…` file in `lib/Migration`.

### Git hooks

[lefthook](https://lefthook.dev/) runs these on every commit (see `lefthook.yml`). Files the hooks
fix are re-staged automatically.

| Staged files                                                             | What runs                                                               |
| ------------------------------------------------------------------------ | ----------------------------------------------------------------------- |
| `*.ts`, `*.vue`                                                          | `eslint --fix`                                                          |
| `*.scss`, `*.vue`, `*.ts`, `*.md`, `*.json` (except `openapi.json`)      | `prettier --write`                                                      |
| `*.php`                                                                  | `make php-cs-fixer`, then `make lint-ocp`, `make test` and `make psalm` |
| `psalm.xml`, `tests/stubs/*`                                             | `make psalm`                                                            |
| `*Controller.php`, `lib/Capabilities.php`, `lib/ResponseDefinitions.php` | `make openapi`, staging the regenerated `openapi.json`                  |
| `appinfo/info.xml`                                                       | `make lint-appinfo` and `make lint-ocp`                                 |
| `composer.lock`                                                          | `make lint-ocp`                                                         |

### GitHub workflows

Most workflows are thin wrappers around the reusable workflows in
[chenasraf/workflows](https://github.com/chenasraf/workflows), pinned to the `nextcloud-latest` tag.
Every wrapper passes `path-filters: '**'`, so each check runs on every change: a filtered-out job
reports success, so a commit touching nothing a check watches would otherwise paint over the
previous commit's failure.

| Workflow file                      | What it does                                                                                    |
| ---------------------------------- | ----------------------------------------------------------------------------------------------- |
| `block-unconventional-commits.yml` | Blocks PRs with commit messages that aren't Conventional Commits.                               |
| `build-npm.yml`                    | Runs `pnpm build`.                                                                              |
| `lint-appinfo-xml.yml`             | Validates `appinfo/info.xml` against the App Store schema.                                      |
| `lint-eslint.yml`                  | Runs ESLint.                                                                                    |
| `lint-ocp-compat.yml`              | Runs `scripts/check-ocp-compat.php`. See [Server API compatibility](#server-api-compatibility). |
| `lint-openapi.yml`                 | Regenerates the OpenAPI spec and fails if `openapi.json` isn't committed.                       |
| `lint-php-cs.yml`                  | Runs `composer run cs:check`.                                                                   |
| `lint-php.yml`                     | Runs `composer run lint` across the supported PHP versions.                                     |
| `phpunit-mysql.yml`                | Runs PHPUnit against MySQL across the supported server versions.                                |
| `phpunit-pgsql.yml`                | Runs PHPUnit against PostgreSQL across the supported server versions.                           |
| `psalm-matrix.yml`                 | Runs Psalm against every supported server version's OCP stubs.                                  |
| `vitest.yml`                       | Runs the frontend tests.                                                                        |
| `release.yml`                      | Release Please: opens the release PR, then builds, uploads and submits the release when merged. |

`release.yml` needs these repository secrets: `RELEASE_PLEASE_TOKEN` (a personal access token, so
the release PR triggers the other workflows), `NEXTCLOUD_API_TOKEN` (App Store) and
`NEXTCLOUD_APP_PRIVATE_KEY` (the app's signing key, PEM).

### Testing

Frontend tests use [Vitest](https://vitest.dev/) and
[Vue Test Utils](https://test-utils.vuejs.org/), with each `*.test.ts` file next to the file it
tests. They run on happy-dom, which keeps hex colours as written rather than converting them to RGB.

PHP tests live in `tests/unit` and `tests/integration` and run inside Nextcloud:

```bash
make test-docker                              # in a running nextcloud-docker-dev container
NEXTCLOUD_ROOT=~/path/to/nextcloud make test  # against a local server checkout
```

Either way they run against whichever Nextcloud is checked out, which is one version out of the
range `appinfo/info.xml` supports. A green local run is therefore no evidence the code works on the
oldest supported server; CI's oldest matrix leg is.

#### End-to-end sync test

`make test-e2e` syncs against a real Habitica account inside the Nextcloud container. It is never
part of `make test`, `make test-docker` or CI, and needs `HABITICA_USER_ID` and
`HABITICA_API_TOKEN`, read from `.env` through [dotenvx](https://dotenvx.com/) when they aren't set.

The account can be one in real use: the test only touches items it created. It syncs a throwaway
Nextcloud account through a tag of its own, names everything it creates with the `[nc-test] e2e`
prefix, and records each Habitica ID in `tests/e2e/.ledger.json` before relying on it. Cleanup
deletes only recorded IDs that still carry the prefix, at the end of the run and again at the start
of the next one, so a run that crashed halfway is tidied up later. Habitica's rate limit makes a run
take a few minutes.

### Static analysis

[Psalm](https://psalm.dev/) analyses `lib/` at error level 1. Run it with `make psalm` (cached) or
`composer run psalm` (cold, as CI does); the pre-commit hook runs it whenever PHP changes.

`psalm.xml` suppresses a few issue types that misfire on every Nextcloud app, each with its reason
next to it: classes wired up by `info.xml` and the DI container look unused, OCP docblocks promise
stricter types than the server returns, and PHPUnit cannot mock final classes. Suppress anything
app-specific the same way, by issue type and with the reason alongside, rather than with a baseline.

`tests/stubs/oc.phpstub` declares the handful of server internals the `nextcloud/ocp` package does
not ship (`OC\Hooks\Emitter`, `OC\DB\Connection`, `OC\DB\SchemaWrapper`) and types `IResult` rows as
string-keyed arrays. Without it, Psalm resolves those types to `mixed` and hides real type errors
behind Mixed\* noise.

CI analyses against the OCP stubs of every supported server version, so a suppression that matches
nothing under one version can still be needed under another — which is why
`findUnusedIssueHandlerSuppression` is off.

### Server API compatibility

Every `OCP\…` symbol used in `lib/` or `tests/` must exist on the `min-version` in
`appinfo/info.xml`, not merely on the server checked out locally or on the OCP stubs pinned in
`composer.json`. Both of those track a newer version and happily resolve a symbol the oldest
supported server does not have.

`make lint-ocp` checks this. It runs on commit and in CI (`lint-ocp-compat.yml`). When a newer API
is genuinely wanted, guard it and provide a fallback; the check accepts a `class_exists()` or
`interface_exists()` guard in the same file:

```php
if (class_exists(UnknownActivityException::class)) {
    return new UnknownActivityException();
}
return new \InvalidArgumentException();
```

A class that implements a newer interface cannot guard its own declaration. Guard the one place that
loads it, and list the file in `GUARDED_FILES` in `scripts/check-ocp-compat.php`.

The check reads `@since` off the type, not its methods, so a method added to an older interface
still needs checking by hand against the Nextcloud source.

### Migrations: boolean columns

Declare `Types::BOOLEAN` columns as `'notnull' => false` with a `'default'`. Do **not** combine
`'notnull' => true` with a boolean default:

```php
$table->addColumn('is_pinned', Types::BOOLEAN, [
    'notnull' => false,
    'default' => false,
]);
```

Doctrine/MySQL binds PHP `false` as `NULL` on a `NOT NULL` column, so the default cannot be honored.
Nextcloud's schema integrity check (run in CI and by `occ db:check`) rejects the combination with
_Column "…" is type Bool and also NotNull, so it can not store "false"_. The entity and service
layer can still treat the column as a strict boolean.

### Releases

[Release Please](https://github.com/googleapis/release-please) turns Conventional Commits on
`master` into a release PR with the version bump and changelog, and bumps the version in
`appinfo/info.xml`. Merging that PR tags the release, builds the App Store tarball, attaches it to
the GitHub release and submits it to the App Store.

`feat:` commits bump the minor version, `fix:` the patch version, and a `!` after the type or a
`BREAKING CHANGE:` footer the major version.
