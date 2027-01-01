# Changelog

All notable changes to this project are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.11.0] - 2027-01-01

### Added

- New employees of Staff Manager are offered for an onboarding plan: with `SUITE_NEWCOMERS_URL` and single sign-on,
  supervisors and administrators see whose employment begins and who has no plan. The form has the person's details
  ready, and a person checks them and chooses the templates. Each employee has one plan, and a second try opens it. A
  plan that was made by hand can be connected to the person.

## [0.10.1] - 2027-01-01

### Changed

- A task from Customer Management, Project Management or Invoicing tells the app by its name in the language
  of the page.

### Fixed

- Single sign-on lets a large office in: 300 requests a minute from one network address instead of 30, which was full after
  15 people had signed in from behind the same address.
- Messages about a date that is too early or too late write the limit in the form of the person's language (8.1.2027, or
  8 Jan 2027), not as 2027-01-08.
- A desk booking and a document of a newcomer have the name of the app once in Finnish: "Lähde: Perehdytys: <name>,
  perehdytyssuunnitelma". Before, it came twice.

### Security

- Three libraries are updated to versions without known faults, with which a long or hostile text could keep the server
  busy (email-validator 4.0.7, CommonMark 2.13.0, nette/utils 4.1.7).

## [0.10.0] - 2026-12-26

### Security

- The library that handles dates is updated to a version without two known faults, with which a very long date text
  could keep the server busy (Carbon 3.17.0).

### Added

- **Isolated mode** for closed networks: with `ISOLATED_MODE=true` the app makes no outbound connections at all, whatever
  the other settings say. Single sign-on and the features of Business Suite are off, and people sign in with
  passwords. Administrators see a badge and the settings that are ignored. Desks booked and documents added earlier stay
  on the plan's page with their links. Without the setting nothing changes.
- If everyone has used single sign-on when isolated mode is turned on, an administrator gets a password with a code from
  the log of the server.
- The safety card in the suite's example data opens in Document Expiry Tracker, and the example plan opens from there.
  This needs Business Suite 0.19.0; add the example data again after updating.
- The suite's Today shows supervisors and administrators also the others' late and coming tasks in the onboardings they
  follow, with the responsible person, so that it agrees with the number of overdue tasks. **Only my tasks** leaves them out.
- The suite's Today shows the tasks that wait for your confirmation.
- Signing out of Business Suite, or of another of its apps, also ends the session in this app. This needs Business Suite 0.19.0, or the back-channel logout URL in the provider's settings for the app.
- The README tells in which ways the app can be used and what it does together with the other JSP-IT apps.

### Changed

- The link back to Business Suite is always first in the header and says *← Business Suite*, the name of the suite
  in all the texts of the app now. On a narrow screen it is on a row of its own above the app's name.
- In Finnish, this app and the others of Business Suite are called by their Finnish names everywhere, as here
  *Perehdytys*. Earlier the names were partly in English.

### Fixed

- The app follows the language chosen in Business Suite, from the first page on, and a language changed here changes
  in the suite and its other apps too. Before, each app stayed in its own language. This needs Business Suite 0.19.0.
- The header fits every screen from a small phone to a wide display; before, its end could be outside the screen. On a phone
  the language is chosen in the account menu.
- An open task whose deadline has passed is shown as overdue in the suite's Today, like in this app.

## [0.9.2] - 2026-12-26

### Changed

- The example data that JSP-IT Business Suite adds is now that of the example company the suite's apps share: the
  newcomers, the person who sets up their accounts and the meeting rooms are the same as in the other apps.

### Fixed

- With single sign-on, a link to a page in an email or in another app opens that page also when you have to sign in
  first. The link used to open the front page, because the browser leaves the session cookie out of such a visit.
- Two people who sign in or save at the same moment no longer get an error page on SQLite (*database is locked*): the
  other one waits for its turn.

## [0.9.1] - 2026-12-25

### Security

- Updated Laravel to 13.48.0, Symfony to 7.4.27, Guzzle to 8.8.1 and league/commonmark to 2.11.4, which fix known
  vulnerabilities, some of them rated high (the release notes name them). No visible changes.

### Changed

- The README screenshots are retaken and also come in Finnish (`docs/screenshots/fi/`).

## [0.9.0] - 2026-12-13

### Added

- Documents to keep valid: with `SUITE_DOCUMENTS_URL` and single sign-on, the supervisor of an onboarding that is
  not archived (or an administrator) adds the newcomer's expiring documents, such as a hygiene passport, an
  occupational safety card, a work permit or a driving licence, to the suite's Document Expiry Tracker from the
  plan's page: the category comes from Document Expiry Tracker, the newcomer is the holder and, when they have an
  account, the responsible person who gets the reminders, and the document links back to the plan.
- The plan's page lists the documents with a link to each, the expiry date and the status that Document Expiry
  Tracker tells (valid, expiring soon, expired, does not expire, archived, renewed), asked with the person's own
  access token at most once a minute for each document. **Remove** takes a document off the plan and leaves it in
  Document Expiry Tracker.
- Adding is idempotent: the form's random key gives the `Idempotency-Key`
  `employee-onboarding:plan:<plan id>:document:<form key>`, so a form sent twice adds one document. When Document
  Expiry Tracker is down or refuses the document, the form keeps what was typed and tells why.
- The documents are in the plan's JSON export (`expiring_documents`) and in the suite export and import
  (`data.planDocuments`), with their links rewritten like the other links to suite apps. The example data has an
  occupational safety card for the warehouse newcomer.

### Changed

- A new table for the documents (migration applied automatically).

## [0.8.0] - 2026-12-13

### Added

- `GET /api/suite/notifications?since=`: the person's notifications for the bell of the JSP-IT Business Suite
  dashboard, from what the plans already hold: tasks given to the person by name by someone else
  (`task_assigned`), their open tasks due within the "due soon" days (`task_due`) or late (`task_overdue`), tasks
  marked done by someone else that wait for their confirmation (`task_to_confirm`), and new onboardings where they
  are the new employee or the supervisor (`new_onboarding`). Stable ids, newest first, at most 100; archived plans
  give none. Five kinds, so each can be turned off in the dashboard.
- **Suite bar**: with single sign-on and `SUITE_URL`, the header shows the suite's bell with the number of unread
  notifications next to the link back to the dashboard, and the suite administrators' messages as banners under the
  header, with **Read more** and **Dismiss**. The page loads it after it has appeared from `GET /suite-bar`, which asks
  the dashboard with the person's own access token (3 seconds at most, kept for a minute), and refreshes the count
  every five minutes. Nothing shows when the dashboard is down, slow or answers something unexpected.
- New optional setting `SUITE_INTERNAL_URL`: the dashboard's address for calls from the server, for example
  `http://portal:8080` in the suite's Compose network. Without it `SUITE_URL` is used.

### Changed

- The errors of the suite endpoints carry a stable code next to the message, `{"error": "...", "message": "..."}`
  (`unauthorized`, `invalid_token`, `forbidden`, `not_found`, `validation`, `unavailable`), as in the JSP-IT
  interoperability standard.

## [0.7.0] - 2026-12-12

### Added

- `GET /api/suite/tasks?ids=…`: the status of tasks sent from other apps of JSP-IT Business Suite (`open`, `done`
  or `cancelled`, with when it was done), so that Meeting Minutes can follow its action items. Any role; only the
  tasks whose plan the person may open.
- Workspace for the first days: with `SUITE_BOOKING_URL` and single sign-on, the supervisor of an onboarding in
  progress (or an administrator) sees which desks or rooms of the suite's Office Booking are free on each of the
  newcomer's first 1 to 5 working days, books one for every day, and sees and cancels the bookings on the plan's
  page. The calls use the person's own access token; days that fail are told with the reason and can be tried
  again, and the booked days are kept.
- The access and refresh tokens of a single sign-on are kept in the encrypted server-side session for these calls,
  refreshed shortly before they expire, and discarded at sign-out.
- The bookings are in the plan's JSON export and in the suite export and import (`data.planBookings`), with their
  links rewritten like the other links to suite apps.

### Changed

- A new table for the bookings (migration applied automatically).

## [0.6.1] - 2026-12-08

### Added

- Dark theme: follows the device's light or dark setting. Printed pages and the PDF completion report stay light.

## [0.6.0] - 2026-12-08

### Added

- `GET /api/suite/export`: all of the organisation's data (settings, templates, onboarding plans with their stages,
  tasks, completions and confirmations, tasks sent from other apps with their source and idempotency key, and the
  people) as one document, for moving to another JSP-IT Business Suite installation. Example data, passwords,
  sessions and single sign-on subjects are left out.
- `GET` and `POST /api/suite/import`: whether the application is empty, and importing an export into an empty
  application in one transaction, with the original ids. Example data is removed first; people are matched by email
  address or created without a password; links to other suite apps can be rewritten. Nothing is sent.

## [0.5.1] - 2026-12-08

### Changed

- Clearer Finnish in the JSP-IT Business Suite dashboard's feed: a completed task says "Kuittasi Maija Virtanen" instead of "Tekijä: Maija Virtanen".

## [0.5.0] - 2026-12-08

### Added

- `GET /api/suite/tasks/targets` and `POST /api/suite/tasks`: other apps of JSP-IT Business Suite, such as Meeting
  Minutes, send tasks into the onboardings in progress with the person's own access token. Supervisors get the
  active plans they supervise as targets and administrators every active plan; employees get none and 403.
- A sent task goes into the plan's current stage as an ordinary task, with its deadline (today or the start date
  without one), its detail as instructions, and the active user whose email address matches the assignee as the
  responsible person (the plan's employee or supervisor in their role); otherwise the person who sent it.
- Tasks show where they came from, with a link: "From Meeting Minutes: Weekly meeting 7.12.2026".
- An `Idempotency-Key` header makes sending a task safe to repeat: the same key from the same person gives the
  earlier task.

### Changed

- The suite is now called JSP-IT Business Suite (it was JSP Business Suite).
- Plan tasks get columns for their source and idempotency key (migration applied automatically).

## [0.4.0] - 2026-12-08

### Added

- `GET /api/suite/agenda`: the feed's day items over a date range, for the JSP Business Suite calendars.
- `GET`, `POST` and `DELETE /api/suite/demo`: marked, removable example data for JSP Business Suite administrators.

### Changed

- In the feed, the deadline of a task scheduled on another day has the id `task:<id>:due`, unique over the days.
- The scheduled purge of archived plans leaves the example data alone; it is removed only as a whole.

## [0.3.0] - 2026-12-07

### Added

- `GET /api/suite/feed`: the day's items and today's activity for the JSP Business Suite dashboard feed.
- The feed shows the person's open tasks that are due on the day or scheduled during it, the first days of the new
  employees whose plans the person can open, and the tasks completed during the day in those plans.

## [0.2.1] - 2026-12-06

### Changed

- With single sign-on on and password sign-in off (`AUTH_LOCAL_LOGIN=false`), the sign-in page goes straight to
  single sign-on, so a person already signed in to JSP Business Suite gets in without a click. The page stays, with
  its button, when it shows a message, after signing out (now with a "You have been signed out." notice) and if it
  sent the browser to single sign-on less than a minute ago.

## [0.2.0] - 2026-12-06

Single sign-on and JSP Business Suite integration.

### Added

- Single sign-on with any OpenID Connect provider (`OIDC_ISSUER`, `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET`): the
  authorization code flow with PKCE, a single sign-on button on the sign-in page and sign-out at the provider. People
  are linked to users by the provider's subject or by a verified email address, or created at their first
  sign-in, and get their role (`employee`, `supervisor` or `admin`) from the provider's client roles.
- `AUTH_LOCAL_LOGIN=false` for single sign-on only: no password sign-in, password changes, first-run setup or adding
  users in the application.
- `GET /api/suite/summary` for the JSP Business Suite dashboard: the person's open and overdue tasks, and the
  overdue tasks and onboardings in progress that a supervisor or administrator can see (for employees, the tasks
  waiting for their confirmation), with the person's own permissions.
- `SUITE_URL` shows a link back to the suite dashboard.
- Container images for `linux/amd64` and `linux/arm64` on GitHub Container Registry
  (`ghcr.io/jsp-it/employee-onboarding`).

### Changed

- The users table gets a column for the single sign-on subject, and the password of users created by single
  sign-on is empty (migration applied automatically). The personal-data export includes the subject.
- The Docker image builds its front-end assets and PHP dependencies on the build machine's platform.

## [0.1.0] - 2026-12-05

First release.

### Added

- Reusable onboarding templates with stages and tasks: instructions, a link to material, a responsible person
  (the new employee, the supervisor or a named user), a deadline in working days relative to the start date, a
  duration and an optional confirmation by the employee. Templates can be duplicated, and stages reordered.
- Tasks, trainings and orientation sessions with a time and a place.
- Individual onboarding plans built from one or more templates, with deadlines calculated in working days from the
  start date; every task, stage and deadline can be adjusted afterwards, and more templates added. Moving the start
  date can move the deadlines of open tasks with it.
- Completion tracking: mark tasks done (optionally with a note), reopen them, and confirm them as the employee (or
  on their behalf when they have no account). Plans become completed automatically when every task is done and
  confirmed.
- Progress bars and status (overdue, due soon, open, awaiting confirmation, done) for plans, stages and tasks.
- Supervisor dashboard, plan list with filters, **My tasks** for everyone, and a mobile-friendly employee view with
  a welcome message.
- PDF completion report of a plan, generated without external libraries.
- Archiving and restoring plans, and automatic deletion of archived plans after a configurable retention period
  (`onboarding:purge-archived`, with `--dry-run`).
- Employee, supervisor and administrator roles; first-run setup; account lockout and rate limiting.
- Personal data: export a user's or a plan's data as JSON, export your own data, and delete a user with their own
  plans while reassigning the plans and tasks they were responsible for.
- Finnish and English user interface and reports.
- Docker image and Compose setup with a scheduler service; SQLite by default, PostgreSQL supported.
- Sample data with five example templates (`SEED_DEMO_DATA=true` or `php artisan db:seed`).

[Unreleased]: https://github.com/JSP-IT/employee-onboarding/compare/v0.11.0...HEAD
[0.11.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.10.1...v0.11.0
[0.10.1]: https://github.com/JSP-IT/employee-onboarding/compare/v0.10.0...v0.10.1
[0.10.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.9.2...v0.10.0
[0.9.2]: https://github.com/JSP-IT/employee-onboarding/compare/v0.9.1...v0.9.2
[0.9.1]: https://github.com/JSP-IT/employee-onboarding/compare/v0.9.0...v0.9.1
[0.9.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.6.1...v0.7.0
[0.6.1]: https://github.com/JSP-IT/employee-onboarding/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.5.1...v0.6.0
[0.5.1]: https://github.com/JSP-IT/employee-onboarding/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.2.1...v0.3.0
[0.2.1]: https://github.com/JSP-IT/employee-onboarding/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/JSP-IT/employee-onboarding/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/JSP-IT/employee-onboarding/releases/tag/v0.1.0
