Employee Onboarding 0.3.0 brings the day's onboarding work to the "Today" feed of the [JSP Business Suite](https://github.com/JSP-IT/jsp-business-suite) dashboard.

## Highlights

- **Suite feed endpoint** `GET /api/suite/feed`: the day's items and today's activity for the suite dashboard's feed, with the same single sign-on tokens and permissions as the suite summary.
- **Your tasks of the day**: the open tasks you are responsible for that are due on the day (warning), and orientation sessions and trainings scheduled during the day at their time, with their end and place.
- **First days**: the new employees who start on the day, in the plans you can open.
- **Today's activity**: the tasks completed during the day in the plans you can open, with who completed them.
- **Container images** for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.3.0`.

## Upgrading

Replace the application or image; there are no database changes and no new settings. Without single sign-on the endpoint answers 404 and nothing changes.

## Downloads

`employee-onboarding-v0.3.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
