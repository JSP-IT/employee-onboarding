First release of Employee Onboarding, a self-hosted onboarding planner for small and medium-sized businesses. Build onboarding plans from reusable templates, give every task a responsible person and a deadline, follow each new employee's progress, let employees complete and confirm their tasks on their phone, and export a PDF completion report. Finnish and English.

## Highlights

- **Reusable templates** with stages and tasks: instructions, links to material, a responsible person, deadlines in working days from the start date, and optional confirmation by the employee. Five example templates included: first working day, first working week, IT equipment and accounts, workplace safety orientation and general company introduction.
- **Individual plans** built from one or more templates in one step; every task, stage and deadline can be adjusted afterwards.
- **Tasks, trainings and orientation sessions** with clear ownership: the new employee, the supervisor or a named person such as IT support. Everyone sees their open tasks in **My tasks**.
- **Progress tracking** with progress bars and overdue, due-soon and awaiting-confirmation status on the dashboard, plans and stages.
- **Completion confirmations**: who completed and who confirmed each task, and when, with optional notes.
- **Mobile-friendly employee view** with a welcome message from the supervisor and the next tasks.
- **PDF completion report** with every task, deadline, completion and confirmation, and signature lines.
- **Privacy**: role-based access (employee, supervisor, administrator), minimal personal data, JSON export of a person's or a plan's data, deletion of users with reassignment of their plans and tasks, and automatic deletion of archived plans after a retention period.
- **Security**: account lockout and rate limiting, encrypted `SameSite=Strict` sessions, CSRF protection and a strict Content Security Policy. No external services or telemetry.
- **Self-hosted**: Docker image and Compose setup with a scheduler service; SQLite by default, PostgreSQL supported.

## Getting started

```bash
git clone https://github.com/JSP-IT/employee-onboarding.git
cd employee-onboarding
docker compose up -d
```

Open http://localhost:8080 and create the administrator account. Add `SEED_DEMO_DATA=true` to try it with sample data (sign in as `supervisor@example.com`, `employee@example.com` or `admin@example.com` with the password `demo-password`). See the [README](https://github.com/JSP-IT/employee-onboarding#readme) for the roles, privacy considerations, the scheduler and installing without Docker.

## Downloads

`employee-onboarding-v0.1.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
