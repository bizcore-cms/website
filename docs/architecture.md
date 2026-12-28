# BIZCORE foundation architecture

## Architecture decision

BIZCORE currently runs as a native PHP application: `index.php` and
`account.php` are the web entry points, `lib/` contains the PHP application
logic, and `assets/` contains the vanilla JavaScript and CSS. The repository
uses Composer for the AWS SDK needed by R2, but has no Laravel installation,
frontend framework, or build pipeline. The installed PHP CLI is 8.4; local
SQLite is provided by PDO.

The foundation will remain dependency-light native PHP 8.3+ with PDO rather
than introducing Laravel or React/Vue as a rewrite. This preserves current
behavior, limits deployment requirements on Hostinger, and avoids adding a
second framework before the current application has a testable migration
path. Production continues to use MySQL/MariaDB through PDO; local development
and tests use SQLite. PHP extensions and external service credentials are
deployment prerequisites, not bundled dependencies.

## Runtime and responsibility boundaries

The current public document root remains the repository root for compatibility
with the existing Hostinger deployment. Do not expose `.env`, `data/`, or
private uploads through the web server; production should set the document
root to a public directory when the Hostinger plan permits it, otherwise deny
direct HTTP access to those paths.

| Area | Current or planned location | Responsibility |
|---|---|---|
| Web entry points and pages | `index.php`, `account.php` | Request handling, page rendering, redirects |
| Authentication and session rules | `lib/auth.php` | Registration, login, admin identity, CSRF, session state |
| Database connection and initialization | `lib/database.php`, `database/migrations/` | PDO drivers, additive schema changes |
| Onboarding and profile logic | `lib/onboarding.php`, `profiles` schema | Validated profile persistence and completion |
| Calendar and event rules | `lib/calendar.php` | Calendar permissions, event CRUD, recurrence, attendee visibility, and reminders |
| Dashboard aggregates and workspace items | `lib/dashboard.php` | Database-backed metrics, activity, projects, folders, files, messages, and drafts |
| Notification delivery and preferences | `lib/notifications.php` | User-scoped history, unread counts, preferences, and reminder dispatch |
| Team invitations and workspace membership | `lib/workspace.php` | Invitation creation/acceptance, multi-workspace membership, and active-workspace switching |
| Email delivery | `lib/email.php` | Resend API integration and reusable transactional templates |
| Browser presentation | `assets/css/`, `assets/js/` | Responsive UI and progressive enhancement |
| Automated checks | `tests/` | Isolated SQLite integration and unit tests |
| Protected state-changing actions | `api.php` | CSRF-protected event, invitation, notification, workspace-resource, and file-upload actions |
| Scheduled reminders | `cron/calendar-reminders.php` | CLI-only reminder dispatch for Hostinger Cron |
| Trial lifecycle | `cron/billing-trial-expiration.php` | CLI-only once-per-workspace trial-expiration notifications without deleting data |
| Cloud storage | `lib/storage.php` | R2 client, presigned transfers, quotas, drive/file hierarchy, and sharing authorization |
| R2 namespaces | `scripts/provision-r2-namespaces.php` | CLI provisioning for user/drive/private-upload prefixes and AppZone-only app asset prefixes |
| Applications and documents | `lib/apps.php` | Workspace app permissions, installation requests, private documents, note metadata, and rich-text/workbook validation |
| Marketplace and billing | `lib/billing.php`, `stripe-webhook.php` | Host-only Stripe Checkout, saved recurring catalog prices, plan changes, app subscriptions, webhook verification/idempotency, and allowance snapshots |
| AI Assistant | `lib/assistant.php` | User-scoped conversations/attachments, authorized read-only workspace context, real provider requests, streaming, and quota accounting |
| Office exports | `lib/office_exports.php` | Create DOCX/XLSX packages using the PHP zlib extension without requiring ZipArchive |
| Future services | `lib/services/` | Payment, queue, and additional provider integrations |
| Administration foundation | `admin.php` | Protected system overview; management features remain later work |

Keep user input validation and authorization in server-side PHP. Database
access uses prepared PDO statements. Passwords use PHP's password API, session
cookies are HTTP-only and SameSite, and state-changing forms require CSRF
tokens. External services must be represented by server-side interfaces and
remain disabled until their credentials and webhooks are configured.

## Database and migration strategy

`BIZCORE_DB_DSN` may supply a complete PDO DSN. Otherwise configure
`BIZCORE_DB_HOST`, `BIZCORE_DB_PORT`, `BIZCORE_DB_NAME`, `BIZCORE_DB_USER`,
and `BIZCORE_DB_PASSWORD` for MySQL/MariaDB. With no DSN or host, local
development uses `data/bizcore.sqlite`.

Schema changes are additive and repeatable. A migration records its completed
version and must never drop or truncate existing tables or user records.
The first compatibility migration records the repository's existing core
schema bootstrap; the following foundation migration adds new canonical
tables and copies legacy profile, membership, and invitation rows.
Existing table names remain supported during the transition:

| Foundation concept | Existing schema |
|---|---|
| Workspace members | `workspace_memberships` |
| Invitations | `workspace_invites` |
| User profile source | `onboarding_profiles` (copied to `profiles`) |

New schema should use foreign keys, explicit unique constraints, indexes, and
intentional delete behavior. Any future rename must include a data-preserving
compatibility migration; application code must not assume a clean database.

The dashboard/calendar migration adds `calendars`, `calendar_permissions`,
`calendar_events`, `event_attendees`, `event_reminders`, and
`event_attachments`; it also adds workspace `files`, `folders`, application
catalog/install/request tables, projects, messages, and document drafts.
Existing users receive a personal calendar, mandatory application installs,
notification preference defaults, and a UTC timezone default. Registration
provisions the same defaults transactionally. No existing records or tables
are removed.

The Cloudflare R2 migration links storage drives, files, and folders to
workspaces and adds upload reservations, file versions, favorites, shares,
share history, and purchased-storage allowance records. Existing local file
rows remain marked `local` and are not deleted; all new uploads require R2.
Every R2 object transfer uses a short-lived server-signed URL. Browser code
receives no secret key, permanent public URL, or bucket credential.

Calendar event timestamps are stored in UTC. Event recurrence is expanded in
the event's IANA timezone and bounded to a two-year recurrence window. Every
calendar query is filtered by its per-user permission and event visibility.
Private events are returned only to their creator or explicitly invited
attendees, even when other calendar members can view the shared calendar.
Event attachments and existing workspace uploads remain outside public access
in `private/`; their authenticated routes preserve legacy behavior. New drive
objects live in a private R2 bucket beneath the username/drive/folder key
hierarchy. Database folder rows remain authoritative, and every preview,
download, rename, move, share, and delete is permission-checked server-side.
R2 upload reservations lock the workspace plan row while checking usage and
capacity, so concurrent upload starts cannot overrun quota. Expired
reservations are reconciled on the next upload attempt.

## Deployment and configuration

The application remains deployable on Hostinger using PHP 8.3+, PDO SQLite
locally, and PDO MySQL on the production account. Composer installs the AWS
SDK for PHP used by the S3-compatible R2 integration. Set secrets in the
private server environment, not source control. The checked-in `.env.example`
documents variable names only. Billing, AI, and background workers still
require their own provider integrations and tests.

For schema changes, back up the database, run `php migrate.php` from the
project directory, and check its exit status before deploying application
code. Keep `data/` and private profile images out of public HTTP access and
include them in the backup policy.

## Current foundation scope

The foundation includes secure identity, additive user/workspace/role schema,
verification and onboarding, a protected administrator overview, and a
database-backed dashboard and calendar. The calendar includes month/week/day/
agenda views, attendee invitations, private events, shared calendars,
permissions, recurrence, reminders, and private attachments. Notifications
include in-app history, read state, category preferences, and Resend email
templates. Workspace invitations preserve Team Member role and support
switching between a member's own and joined workspaces.

The front end remains native PHP and vanilla JavaScript; the repository has no
frontend package manager or existing calendar dependency. A fixed six-week
server-rendered month grid and server-calculated date ranges are used rather
than introducing a third-party CDN runtime. Reminder delivery requires the
Hostinger Cron entry documented in the root README. Production MySQL and live
Resend delivery require credentials and were not verifiable in the local
SQLite-only environment. R2 production operations require valid bucket
credentials and the real upload/download integration check. Billing-provider
actions, support reply flows, and third-party AppZone integrations remain later
work. The Assistant provider client and usage metering are implemented, but
live requests require private provider credentials and were not verifiable in
the local environment.

## Foundation file inventory

| File | Change |
|---|---|
| `.htaccess`, `data/.htaccess` | Deny direct access to private configuration, data, and internal source directories on Apache-compatible hosting. |
| `.env.example` | Document database, R2, AI provider/metering, mail sender, and administrator variable names without secrets. |
| `.gitignore` | Ignore development email logs, private uploads, and Composer vendor files. |
| `composer.json` | Declare the AWS SDK for PHP used by the R2 S3-compatible client. |
| `README.md` | Add architecture, local setup, environment, Hostinger, and scope documentation. |
| `admin.php` | Add the authenticated administration overview. |
| `account.php` | Add Resend configuration warnings and the authenticated invitation-acceptance view; preserve onboarding and sign-in. |
| `api.php` | Handle CSRF-protected calendar, invitation, workspace, notification, resource, upload, and private download actions. |
| `assets/css/app.css` | Add responsive dashboard, calendar, notification, and workspace-resource styles; retain earlier landing-page changes. |
| `assets/js/app.js` | Persist appearance and control New-item/event dialogs and responsive menus. |
| `index.php` | Render database-backed dashboard, calendar, notification, message, document, and storage views. |
| `lib/auth.php` | Generate verification tokens, enforce verified login, rate-limit logins, and provision calendar/app/storage defaults for new users. |
| `lib/authorization.php` | Assign roles and check workspace-scoped permissions. |
| `lib/calendar.php` | Enforce per-calendar access, event visibility, recurrence, CRUD, and attendee invitations. |
| `lib/database.php` | Enable SQLite foreign keys and run versioned migrations. |
| `lib/dashboard.php` | Query real workspace metrics and persist workspace-created items/activity. |
| `lib/email.php` | Deliver reusable templates through Resend; fail clearly when credentials are absent. |
| `lib/migrations.php` | Track and execute additive migrations. |
| `lib/notifications.php` | Persist user notifications, preferences, read state, and calendar reminders. |
| `lib/storage.php` | Configure R2, sign uploads/downloads, reserve quota, sequence drives, authorize file operations/shares, and create safe previews. |
| `scripts/provision-r2-namespaces.php` | Create private `.keep` objects for current user/drive/upload roots and active AppZone apps in R2. |
| `lib/apps.php` | Enforce workspace app access and Host review, persist private user-owned documents, sanitize HTML, and validate workbook JSON. |
| `lib/assistant.php` | Handle real server-side provider requests, SSE streaming, private conversation/attachment access, read-only context, and per-workspace quota accounting. |
| `lib/office_exports.php` | Package Wordbase and spreadsheet exports as DOCX/XLSX Office files. |
| `lib/onboarding.php` | Read and write the canonical `profiles` table. |
| `lib/workspace.php` | Create/accept team invitations, preserve member role, and switch active workspaces. |
| `migrate.php` | Apply migrations from CLI only. |
| `cron/calendar-reminders.php` | Run due calendar reminder processing from CLI. |
| `database/migrations/20261228_000000_legacy_core.php` | Record the existing additive core-schema bootstrap. |
| `database/migrations/20261228_000001_foundation.php` | Add canonical roles, profiles, workspace membership, invitations, plans, subscriptions, payments, notifications, audit, login-limit, and preference tables; preserve legacy rows. |
| `database/migrations/20270110_000001_dashboard_calendar.php` | Add dashboard, calendar, file, app, workspace-resource, notification-preference, timezone, and calendar-permission schema. |
| `database/migrations/20270111_000001_cloud_storage.php` | Add drive/workspace links, upload reservations, file versions, favorites, shares, history, and storage add-on records. |
| `database/migrations/20270112_000001_apps_assistant.php` | Add app catalog metadata, document capabilities, private Assistant records, and usage tracking. |
| `database/migrations/20270113_000001_r2_appzone_namespaces.php` | Give only optional AppZone marketplace apps an R2 prefix; default BIZCORE apps retain no app namespace. |
| `database/migrations/20270114_000001_r2_user_uploads.php` | Track R2 storage for private profile images, calendar attachments, and Assistant attachments; legacy local files remain supported. |
| `assets/js/apps.js`, `assets/js/spreadsheet-formulas.js`, `assets/js/spreadsheet.js` | Control app/editor/chat interactions and editable workbook formulas, sheets, sorting, filtering, and export. |
| `tests/run.php` | Add isolated SQLite tests for migrations, identity, dashboard/storage quotas, calendar permissions, notifications, application requests, private documents, Assistant isolation/metering, and export generation. |
| `tests/r2-integration.php` | Verify a real presigned R2 upload/download round-trip and remove its temporary object. |

The tracked local SQLite database was not changed during validation; migration
and HTTP smoke tests used isolated databases.
