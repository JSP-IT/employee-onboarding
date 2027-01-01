Employee Onboarding 0.11.0 offers the new employees of Staff Manager for an onboarding plan. Staff Manager 0.4.0 or later is needed for it.

## Added

- New employees of Staff Manager are offered for an onboarding plan: with `SUITE_NEWCOMERS_URL` and single sign-on, supervisors and administrators see whose employment begins and who has no plan. The form has the person's details ready, and a person checks them and chooses the templates. Each employee has one plan, and a second try opens it. A plan that was made by hand can be connected to the person.

## Upgrading

Take a backup first, as before every update. Then pull the new image and restart the container, or replace the application. The database is updated by itself at the start. The new setting `SUITE_NEWCOMERS_URL` is optional; without it nothing changes.

Business Suite 0.22.0 uses this version. Update there the whole suite as its README tells; an older suite stays with version 0.10.

## Downloads

`employee-onboarding-v0.11.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`. Container images for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.11.0` (or `:0.11`).

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
