# Changelog

All notable changes to this project are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

[Unreleased]: https://github.com/JSP-IT/employee-onboarding/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/JSP-IT/employee-onboarding/releases/tag/v0.1.0
