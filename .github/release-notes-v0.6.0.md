Employee Onboarding 0.6.0 lets a [JSP-IT Business Suite](https://github.com/JSP-IT/jsp-business-suite) move all of the app's data to another installation, for example from a hosted suite to the organisation's own server, with one export and one import. No lock-in.

## Highlights

- **Suite export** `GET /api/suite/export` (administrators): the settings, the templates and the onboarding plans with their stages and tasks, completions and confirmations, the tasks sent from other suite apps with their source and idempotency key, and the people, as one JSON document. Records keep their ids, so links to them keep working. Example data, passwords, sessions and single sign-on subjects are never exported.
- **Suite import** `GET` and `POST /api/suite/import` (administrators): tells whether the app is empty and takes an export into an empty app, all or nothing. Example data is removed first. People are matched by their email address or created without a password, and get their role at their first single sign-on. Links to other suite apps (a task's source and material links) follow the suite to its new addresses.
- **Nothing is sent**: the import sends no email or notifications.
- **Container images** for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.6.0`.

## Upgrading

Replace the application or image; the database migration that adds two columns to the settings table for the last import runs at start (or with `php artisan migrate`). There are no new settings. The image accepts import requests of up to 64 MB; without the image, allow that size for `/api/suite/import` in PHP (`post_max_size`) and in the web server. Without single sign-on the suite endpoints answer 404 and nothing changes.

## Downloads

`employee-onboarding-v0.6.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
