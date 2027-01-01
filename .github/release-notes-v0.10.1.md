Employee Onboarding 0.10.1 fixes the single sign-on of a large office, the form of dates in messages, and updates three libraries.

## Changed

- A task from Customer Management, Project Management or Invoicing tells the app by its name in the language of the page.

## Fixed

- Single sign-on lets a large office in: 300 requests a minute from one network address instead of 30, which was full after 15 people had signed in from behind the same address.
- Messages about a date that is too early or too late write the limit in the form of the person's language (8.1.2027, or 8 Jan 2027), not as 2027-01-08.
- A desk booking and a document of a newcomer have the name of the app once in Finnish: "Lähde: Perehdytys: <name>, perehdytyssuunnitelma". Before, it came twice.

## Security

- Three libraries are updated to versions without known faults, with which a long or hostile text could keep the server busy (email-validator 4.0.7, CommonMark 2.13.0, nette/utils 4.1.7).

## Upgrading

Take a backup first, as before every update. Then pull the new image and restart the container, or replace the application. No database changes and no new settings.

Business Suite 0.21.0 uses this version, and so does 0.20.0 after `docker compose pull && docker compose up -d`.

## Downloads

`employee-onboarding-v0.10.1.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`. Container images for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.10.1` (or `:0.10`).

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
