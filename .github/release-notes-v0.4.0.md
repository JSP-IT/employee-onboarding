Employee Onboarding 0.4.0 gives the [JSP Business Suite](https://github.com/JSP-IT/jsp-business-suite) the onboarding deadlines of any date range for its calendars, and example data that its administrators can add and remove with one button.

## Highlights

- **Suite agenda endpoint** `GET /api/suite/agenda?from=YYYY-MM-DD&to=YYYY-MM-DD&tz=<time zone>`: the day items of the feed for every day of a range of up to 92 days (at most 500 items, sorted by time), with the same single sign-on tokens, roles and permissions as the feed, and the same ids, so the suite can merge the two.
- **Your onboarding calendar**: the open tasks you are responsible for on their deadline (all day) or at their scheduled time with their end and place, and the first days of the new employees whose plans you can open.
- **Suite example data endpoint** `/api/suite/demo`: `GET` tells whether example data is there for any role, `POST` adds a fresh set and `DELETE` removes it, for administrators only.
- **Realistic example data**: the five example templates and ten onboardings of a small Finnish company in Finnish or English, with overdue, unconfirmed and today's tasks, a first day today, upcoming starts, completed and archived plans, and tasks completed earlier today. The administrator who adds it supervises some of the plans and gives the company introduction sessions, so the suite dashboard shows their own work.
- **Safe to remove**: every example row is marked in the database and only marked rows are removed. Real plans and tasks that refer to an example person stay, and move to the administrator or the plan's supervisor as when a user is deleted. The fictitious people have `.invalid` addresses, no password and no single sign-on link, so nobody can sign in as them. The example data never triggers anything real: the app sends no email or notifications, and the scheduled purge of archived plans leaves the example plans alone.
- **Container images** for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.4.0`.

## Upgrading

Replace the application or image; the database migration that adds the example data marks runs at start (or with `php artisan migrate`). There are no new settings. Without single sign-on the endpoints answer 404 and nothing changes. A task scheduled on another day than its deadline now has the id `task:<id>:due` for its deadline in the feed, so that the ids stay unique over the days.

## Downloads

`employee-onboarding-v0.4.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
