Employee Onboarding 0.9.2 opens the right page from links in emails and other apps. Updating is worth it if you use single sign-on.

## Fixed

- With single sign-on, a link to a page in an email or in another app opens that page also when you have to sign in first. It used to open the front page.
- Two people who sign in or save at the same moment no longer get an error page on SQLite.

## Changed

- The example data that JSP-IT Business Suite adds is now about one example company in every app, with the same people, rooms and customers.

## Upgrading

Replace the application or image. There is no database migration and no new setting. The JSP-IT Business Suite uses the image tag `:0.9`, so `docker compose pull` there brings this version.

## Downloads

`employee-onboarding-v0.9.2.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`. Container images for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.9.2` (or `:0.9`).

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
