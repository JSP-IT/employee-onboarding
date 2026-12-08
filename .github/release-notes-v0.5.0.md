Employee Onboarding 0.5.0 takes tasks from the other apps of [JSP-IT Business Suite](https://github.com/JSP-IT/jsp-business-suite), so that, for example, an action item agreed in a meeting in Meeting Minutes lands in the new employee's onboarding plan. The suite is now called JSP-IT Business Suite (it was JSP Business Suite).

## Highlights

- **Suite task endpoints** `GET /api/suite/tasks/targets` and `POST /api/suite/tasks`: another app of the suite sends a task from its server with the person's own single sign-on access token, and Employee Onboarding applies the person's own role and permissions.
- **Targets**: the onboardings in progress that the person may add tasks to, with the new employee's name, the job title, the start date and the current stage. Supervisors get the plans they supervise and administrators every active plan; employees get none.
- **Like a task added on the plan's page**: the task goes into the plan's current stage as an ordinary task, with its deadline and its detail as instructions. The responsible person is the active user whose email address matches the assignee (the plan's employee or supervisor in their role), otherwise the person who sent it. It shows up in the plan, My tasks, the dashboards, the suite's numbers, feed and agenda like any other task.
- **Where it came from**: the task shows its source, for example "From Meeting Minutes: Weekly meeting 7.12.2026", with a link to the meeting, in Finnish and English.
- **Safe to repeat**: with an `Idempotency-Key` header the same key from the same person gives the task created earlier instead of a second one, also after the task has been edited.
- **Container images** for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.5.0`.

## Upgrading

Replace the application or image; the database migration that adds the source and idempotency key columns to plan tasks runs at start (or with `php artisan migrate`). There are no new settings: the endpoints are there whenever single sign-on is on, and without it they answer 404 and nothing changes.

## Downloads

`employee-onboarding-v0.5.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
