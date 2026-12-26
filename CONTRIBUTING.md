# Contributing

Thank you for helping to improve Employee Onboarding. Bug reports, translations, documentation, template ideas and
code are all welcome.

## Reporting issues

- Search the existing issues first.
- For bugs, describe what you did, what you expected and what happened, and include the version, browser, database
  and how you run the application (Docker or not). For deadline problems, include the start date, the task's offset
  in the template, today's date and the date you expected.
- Never include real employee information in issues or screenshots; use made-up names.
- Report security problems privately as described in [SECURITY.md](SECURITY.md), not in public issues.

## Development setup

Requirements: PHP 8.4 or 8.5 with `intl`, `pdo_sqlite` and `zlib`, Composer and Node.js 24.

```bash
composer install && npm ci
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --seed
php artisan serve        # http://localhost:8000
npm run dev              # assets with hot reload
```

## Before you open a pull request

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse
vendor/bin/phpunit
npm run build
composer audit && npm audit
php scripts/check-licenses.php
```

CI runs the same checks, the tests on PHP 8.4 and 8.5 with SQLite and on PostgreSQL, and a Docker build and smoke
test.

## Guidelines

The lasting rules of the app, for AI agents too, are in [.github/copilot-instructions.md](.github/copilot-instructions.md);
[AGENTS.md](AGENTS.md) points there.

- **Small, focused pull requests** with a clear description of the change and why it is needed.
- **Onboarding rules** (deadlines, plan creation, completion and confirmation, progress) belong in
  `app/Onboarding`. Add unit tests with hand-calculated dates, including weekends and negative offsets.
- **Tests:** add or update tests with every behaviour change: unit tests for the rules and feature tests for
  pages, permissions, completion, reports and personal data. Freeze the date in tests (`$this->travelTo(...)`).
- **Permissions:** check them on the server with the policies or the `admin`, `supervise` and `manage-templates`
  gates, and limit every new list to what the user may see (`Plan::visibleTo()`, `PlanTask::assignedTo()`).
- **Personal data:** store only what onboarding needs. A new field about a person must be included in the JSON
  export (`App\Onboarding\PersonalData`) and removed when the person or the plan is deleted.
- **Database changes:** add a new migration; never edit a released one. Keep SQLite and PostgreSQL working.
- **Translations:** every user-visible text goes into both `lang/en` and `lang/fi` (a test checks that the keys and
  placeholders match and that every key used in the code exists). Format dates with `App\Support\Format`.
- **Front end:** no inline scripts or styles (the Content Security Policy blocks them), no external resources, and
  pages must work without JavaScript. Keep colour paired with text or a symbol, label every form field, keep
  everything usable with the keyboard, and check the employee pages on a phone-sized screen.
- **Dependencies:** only with a licence on the allowed list in `scripts/check-licenses.php`; add a line to
  [docs/dependency-licenses.md](docs/dependency-licenses.md) for a new direct dependency.
- **Commits:** write clear messages in English in the imperative mood ("Add …", "Fix …").

## Licence

By contributing you agree that your contributions are licensed under the [MIT licence](LICENSE).
