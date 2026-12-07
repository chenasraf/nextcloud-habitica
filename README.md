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

Building, testing and releasing the app are covered in [DEVELOPMENT.md](DEVELOPMENT.md).
