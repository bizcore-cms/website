# BIZCORE — COMPLETE WEBSITE & APPLICATION DEVELOPMENT SPECIFICATION

## 1. PROJECT OVERVIEW

Build a complete, professional, responsive SaaS business productivity platform called **BIZCORE**.

BIZCORE will combine the functionality of:
- Google Drive (cloud storage and file management).
- ChatGPT (AI Assistant).
- Google Calendar (personal and team scheduling).
- Microsoft 365 (documents and spreadsheets).
- An application marketplace (AppZone).
- Business team management.
- Subscription and membership management.

The application must be designed as a multi-user SaaS platform where individuals and businesses can register, subscribe, purchase applications, manage files, invite team members, and collaborate.

This must become a functional application, not just a frontend demonstration.

Build an MVP first, then expand it into the complete production application.

Do not skip features, create fake functionality, or leave important buttons without working actions.

## Database setup

The application uses SQLite locally and supports MySQL or MariaDB on Hostinger. Configure the database credentials as server environment variables:

- `BIZCORE_DB_HOST`
- `BIZCORE_DB_PORT` (optional, defaults to `3306`)
- `BIZCORE_DB_NAME`
- `BIZCORE_DB_USER`
- `BIZCORE_DB_PASSWORD`

Do not commit the password or place it in a public PHP file. After configuring the variables, run `php migrate.php` from the SSH shell or through a one-time deployment command. The migration creates the schema only; it never drops existing tables.

Alternatively, set `BIZCORE_DB_DSN` to a complete PDO DSN. Keep `BIZCORE_DB_USER` and `BIZCORE_DB_PASSWORD` set with the DSN.

---

# 2. TECHNOLOGY STACK

Use a modern, secure, scalable architecture.

### Backend
- PHP 8.3 or newer.
- Laravel framework.
- REST API architecture.
- Node.js for frontend tooling, build processes, and background services where appropriate.
- Secure authentication and authorization.

### Frontend
- HTML5.
- CSS3.
- JavaScript.
- React or Vue.js.
- Responsive design.
- Modern reusable UI components.
- AJAX/API requests.

### Database
Use MySQL or PostgreSQL.

Store:
- User accounts.
- Membership plans.
- Subscriptions.
- Team memberships.
- Storage records.
- Drive records.
- File metadata.
- Calendar events.
- Application installations.
- App purchases.
- App requests.
- Assistant conversations.
- AI usage.
- Notifications.
- Payment records.
- Administrative logs.

### Cloud storage
Use Cloudflare R2 with its S3-compatible API.

Never expose R2 secret credentials to the browser.

Use server-generated presigned URLs for authorized file uploads and downloads.

### Additional services
- Stripe for recurring subscriptions and payments.
- An AI API provider for BIZCORE Assistant.
- Email service for registration, invitations, notifications, and billing.
- Queue workers for background processing.
- Redis where appropriate for queues and caching.

Keep all API keys, secrets, and credentials in environment variables.

---

# 3. OFFICIAL BIZCORE BRANDING

The application name is BIZCORE.

Create an original, recognizable brand identity.

### Official color palette

| Color | Hex | Purpose |
|---|---|---|
| Blue | #397CC5 | Primary buttons and active selections |
| Orange | #F28A32 | Promotions and featured items |
| Dark Gray | #303236 | Sidebar |
| Medium Gray | #55595E | Secondary buttons |
| Black | #252729 | Main text |
| White | #FFFFFF | Main workspace |
| Light Gray | #F4F5F7 | Backgrounds |

### Design philosophy

The design should be:
- Professional.
- Modern.
- Clean.
- Business-focused.
- Easy to navigate.
- Visually consistent.

Use Zoho WorkDrive and Google Drive as general design inspiration, but create an original BIZCORE interface.

Do not copy their logos, proprietary assets, or exact designs.

### Main layout

Use:
- Fixed dark gray left sidebar.
- White main workspace.
- Compact top navigation.
- Blue primary buttons.
- Orange promotional elements.
- Rounded cards.
- Subtle shadows.
- Clean icons.
- Responsive mobile navigation.

The sidebar must be dark gray, not pure black.

### Sidebar navigation

Place the BIZCORE logo at the very top.

Underneath, display these navigation items in this exact order:

1. Dashboard.
2. Assistant.
3. Calendar.
4. Apps.
5. AppZone.
6. Storage.

After Storage, display an orange Upgrade button.

At the very bottom display:
- Help.
- Support.

Every navigation item must have an icon to its left.

The currently selected page should have a blue background with white text and icons.

Help and Support must stay anchored at the bottom.

Do not move AppZone to the top-right corner. It is a permanent sidebar navigation item.

### Top navigation

Include:
- Global search.
- Notifications.
- Help shortcut.
- User profile.
- Appearance selector.

Provide:
- Light Mode.
- Dark Mode.
- System Default.

Save the user's appearance preference.

---

# 4. USER REGISTRATION AND ACCOUNT SYSTEM

Create a complete registration and login system.

Registration should collect:
- First name.
- Last name.
- Email address.
- Password.
- Password confirmation.
- Acceptance of terms and privacy policy.

Require email verification.

### Unique username generation

Every registered user must receive a unique random username.

Example:

`Y82jK43pW3`

Use a 10-character, case-sensitive, randomly generated alphanumeric identifier to match the supplied example.

Requirements:
- Uppercase letters.
- Lowercase letters.
- Numbers.
- Unique across the entire platform.
- Generated automatically during registration.
- Never reused.
- Protected against collisions using database unique constraints and retry logic.

Do not use the user's email address as their public username.

Users can sign in with either their email address or their case-sensitive username. The configured administrator can sign in through the same login form using `ADMIN_EMAIL` and `ADMIN_PASSWORD` from the server environment or the project-root `.env` file. Keep `.env` private and do not commit it. Administrator credentials are checked separately from member accounts and do not require email verification.

After the first verified sign-in, members complete a 10-step onboarding flow before opening the dashboard. It collects the account/company name, optional company address and phone, company email, optional website and social links, personal name and email, mobile phone, and an optional profile image. Company and personal email default to the login email, with an option to use a different address. The member's generated username is shown as their BIZCORE ID. Uploaded profile images are limited to JPEG, PNG, or WebP and stored outside the public web root.

### Administrator login setup

Copy `.env.example` to `.env` only if a project-root `.env` file does not already exist. Keep any existing settings, then set `ADMIN_NAME`, `ADMIN_EMAIL`, and `ADMIN_PASSWORD` in `.env`. Use an email address you control and generate a unique password locally:

```sh
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Paste the generated value into `ADMIN_PASSWORD` without sharing or committing it. The administrator can then sign in through `account.php?action=login`; no default administrator account is created when these settings are blank or invalid.

### Account types

There are three primary account roles:

**Free Member**
- Individual account.
- No team seats.
- Access to the Free membership allowance.
- Can use default applications.
- Can install eligible free applications.
- Cannot purchase paid AppZone applications until upgrading.

**Host**
- A paid account owner.
- Owns the workspace.
- Manages subscriptions.
- Manages storage.
- Invites Team Members.
- Controls team permissions.
- Purchases applications.
- Approves or rejects application requests.
- Manages shared calendars and files.

**Team Member**
- Invited by a Host.
- Belongs to a Host workspace.
- Uses authorized Host resources.
- Can access shared storage.
- Can access shared calendars.
- Can use installed and authorized applications.
- Can request paid applications.
- Cannot purchase paid applications independently through the Host workspace.
- Cannot change the Host's membership plan.

A Team Member should not become a separate Host simply by accepting an invitation.

Allow a person to have their own individual account and also participate in another person's workspace.

---

# 5. MEMBER PLANS AND PRICING

Create a complete membership subscription system.

Display the following pricing.

| Plan | Monthly | Yearly | Assistant | Storage | Team seats |
|---|---:|---:|---:|---:|---:|
| Free Trial | $0 | N/A | 10 MB | 5 GB | 0 |
| Starter | $9.99 | $99.99 | 50 MB | 20 GB | 1 |
| Standard | $19.99 | $199.99 | 100 MB | 50 GB | 3 |
| Pro | $29.99 | $299.99 | 150 MB | 100 GB | 5 |
| Executive | $49.99 | $499.99 | 250 MB | 250 GB | 10 |
| Corporate PRO | $99.99 | $999.99 | 500 MB | 500 GB | 25 |

Additional plan features:

| Plan | White label | Support | Paid App Downloads |
|---|---|---|---|
| Free Trial | No | Limited | No |
| Starter | No | Limited | Yes |
| Standard | No | 24 hour | Yes |
| Pro | Yes | 24 hour | Yes |
| Executive | Yes | 24 hour | Yes |
| Corporate PRO | Yes | 24 hour | Yes |

Clarify in the implementation that Starter's one seat is the Host's own seat, not an additional invited member. Team seat allowances represent total occupied workspace seats unless otherwise configured.

Free Trial lasts 30 days.

When the trial ends, do not silently delete user data. Restrict paid features according to the configured trial-expiration policy and notify the user to upgrade.

### Billing

Allow:
- Monthly billing.
- Annual billing.
- Plan upgrades.
- Plan downgrades.
- Subscription cancellation.
- Payment method management.
- Billing history.
- Receipts.
- Failed payment notifications.

Use Stripe subscriptions and verified webhooks.

Never rely on a successful frontend redirect alone to confirm payment.

---

# 6. MEMBERSHIP ADD-ONS

Allow Hosts to purchase additional resources.

### Additional team seats

| Additional seats | Monthly | Yearly |
|---|---:|---:|
| +5 | $14.99 | $149.90 |
| +10 | $24.99 | $249.90 |
| +15 | $34.99 | $349.90 |
| +25 | $49.99 | $499.90 |

### Assistant upgrades

| Additional allowance | Monthly | Yearly |
|---|---:|---:|
| +10 MB | $1.99 | $19.90 |
| +25 MB | $3.99 | $39.90 |
| +50 MB | $6.99 | $69.90 |
| +100 MB | $12.99 | $129.90 |
| +250 MB | $29.99 | $299.90 |

### Storage upgrades

| Additional storage | Monthly | Yearly |
|---|---:|---:|
| +10 GB | $1.99 | $19.90 |
| +25 GB | $3.99 | $39.90 |
| +50 GB | $6.99 | $69.90 |
| +100 GB | $12.99 | $129.90 |
| +250 GB | $29.99 | $299.90 |

Allow multiple add-ons where permitted.

Show:
- Current allowance.
- Additional allowance.
- Total allowance.
- Monthly cost.
- Annual cost.
- Next billing date.

Prevent a Host from exceeding their available team seats.

Use clear proration and cancellation rules for recurring add-ons.

---

# 7. DASHBOARD

Create a professional BIZCORE dashboard.

The dashboard should provide an overview of the user's workspace.

### Dashboard components

**Welcome area**
- Welcome back message.
- User's first name.
- Current date.
- New button.

**Statistics cards**
- Storage used.
- Total files.
- Upcoming events.
- Installed applications.
- Team members for Hosts.

**Recent Files**
Display:
- File icon.
- Filename.
- File type.
- Last modified.
- File size.
- Actions menu.

**Upcoming Calendar Events**
Display:
- Event name.
- Date.
- Time.
- Location or meeting link.

**Quick Access**
Display shortcuts to:
- Wordbase.
- Spreadsheets.
- Notes.
- Assistant.

**AppZone promotional banner**
Promote available marketplace applications.

For Hosts, also show team activity and pending app requests.

For Free Members, show an appropriate upgrade promotion.

---

# 8. BIZCORE ASSISTANT — AI CHATBOT

Create a ChatGPT-style conversational AI interface.

The page should have:
- Large central conversation area.
- User messages aligned right.
- Assistant responses aligned left.
- Message composer fixed at the bottom.
- New Chat button.
- Conversation history.
- Search conversations.
- Copy response.
- Regenerate response.
- Thumbs-up and thumbs-down feedback.
- File attachment support.
- Loading indicators.
- Streaming responses where supported.

### Assistant branding

Name: BIZCORE Assistant.

Use a blue AI icon.

### Right-side Apps drawer

Create an Apps button near the top of the Assistant interface.

When clicked, a white panel should slide out from the right side.

The Assistant conversation must remain visible.

The drawer should contain:

- Search Apps.
- Category tabs.
- Installed applications.
- App icons.
- App names.
- Quick application launch buttons.
- Explore More Apps banner.
- Go to AppZone button.
- Quick Tools.

Quick Tools:
- Create Note.
- Track Task.
- New Event.

Include a close X button.

The drawer should only display applications authorized for the current user.

### AI integration

Connect the Assistant to a real AI API.

The AI must support:
- General questions.
- Business writing.
- Summaries.
- Brainstorming.
- Planning.
- File analysis.
- Document assistance.
- Spreadsheet assistance.
- Calendar assistance.

With user authorization, integrate it with BIZCORE Storage, Calendar, Wordbase, Spreadsheets, and Notes.

The Assistant should only access information the logged-in user is authorized to access.

### AI usage tracking

Track each user's Assistant allowance.

Display:
- Monthly allowance.
- Usage to date.
- Remaining allowance.
- Usage history.

Implement the MB-based limits as configurable metering units. Track actual provider tokens and usage costs separately so the platform can control expenses.

Do not allow users to bypass their allowance by opening multiple conversations.

Save conversation history securely.

---

# 9. CALENDAR

Create a professional calendar system inspired by Google Calendar.

### Calendar views
- Month.
- Week.
- Day.
- Agenda.

### Calendar functions
- Create event.
- Edit event.
- Delete event.
- Recurring events.
- Event reminders.
- Color-coded events.
- Event descriptions.
- Start and end times.
- All-day events.
- Location.
- Meeting links.
- Attach files.
- Invite attendees.

### Team calendar

Hosts can create shared calendars.

Team Members can view and interact with calendars according to permissions.

Allow:
- Personal calendars.
- Shared team calendars.
- Private events.
- Team invitations.
- Event permissions.

Private events must not expose their contents to unauthorized members.

### Assistant integration

Allow users to ask Assistant:
- What do I have scheduled today?
- Summarize my week.
- Schedule a meeting.
- Find available meeting times.

Require confirmation before the Assistant creates, changes, or deletes an event.

---

# 10. APPS — APPLICATION LIBRARY

Create an Apps page displaying applications installed in the user's workspace.

### Default applications

These three applications are mandatory and cannot be deleted:

1. Wordbase.
2. Spreadsheets.
3. Notes.

### Wordbase

Build a document editor with:
- Rich text editing.
- Headings.
- Paragraphs.
- Bold and italic.
- Lists.
- Tables.
- Images.
- Page formatting.
- Auto-save.
- Document naming.
- File storage integration.
- Export to DOCX and PDF.

### Spreadsheets

Build a spreadsheet application with:
- Rows and columns.
- Cell editing.
- Basic formulas.
- SUM, AVERAGE, COUNT, MIN, MAX.
- Formatting.
- Multiple sheets.
- Sorting.
- Filtering.
- Auto-save.
- CSV and XLSX export.

### Notes

Build a note-taking application with:
- Create notes.
- Edit notes.
- Delete notes.
- Search notes.
- Categories.
- Favorites.
- Rich text.
- Auto-save.
- Storage integration.

### Additional applications

Create several demo applications.

Examples:
- TaskFlow.
- InvoicePro.
- ClientHub.
- CampaignPro.
- TeamConnect.
- Analytics360.

Each application should have:
- An original icon.
- Application name.
- Description.
- Category.
- Installation status.
- Pricing if applicable.
- Open button.
- Settings.
- Uninstall option where permitted.

Do not allow mandatory applications to be removed.

---

# 11. APPZONE — APPLICATION MARKETPLACE

Build a professional application marketplace.

AppZone should be a separate page in the left sidebar.

### Featured advertising

At the top of AppZone, display TWO featured application advertising banners side by side.

Use:
- One blue featured banner.
- One orange featured banner.

Each banner should include:
- App image.
- App name.
- Short description.
- Monthly price.
- View Details button.

The two featured spots should rotate among approved applications.

### Advertising management

Allow application developers or approved vendors to pay BIZCORE for featured placement.

Provide configurable advertising durations:
- 7 days.
- 14 days.
- 30 days.

The BIZCORE administrator must approve advertisements before publication.

Track:
- Advertising purchases.
- Start date.
- Expiration date.
- Impressions.
- Clicks.
- Featured placement status.

Never display unapproved advertisements.

### Marketplace sections

Below the two featured applications, show:

- All Apps.
- Productivity.
- Business.
- Communication.
- Finance.
- Utilities.
- Free Apps.
- Paid Apps.
- Popular Apps.
- Recently Added.

### Search and filters

Allow users to:
- Search applications.
- Filter by category.
- Filter by free or paid.
- Sort by popularity.
- Sort by price.
- Sort by newest.
- View ratings and reviews.

### Demo application pricing

Create the following example applications:

| Application | Monthly price |
|---|---:|
| TaskFlow | Free |
| InvoicePro | $4.99 |
| ClientHub | $9.99 |
| CampaignPro | $12.99 |
| TeamConnect | $14.99 |
| Analytics360 | $19.99 |

These are demo marketplace listings.

### Application detail page

Every application must have its own detail page.

Display:
- Main application image.
- Application name.
- Developer.
- Description.
- Features.
- Screenshots.
- Ratings.
- Reviews.
- Monthly price.
- Subscription terms.
- Install, Purchase, or Request button.

### Purchasing permissions

Free Members:
- Can install free apps.
- Cannot purchase paid apps.
- Show an upgrade message when they attempt to purchase.

Hosts:
- Can purchase paid applications.
- Can install applications.
- Can manage application subscriptions.
- Can authorize applications for Team Members.

Team Members:
- Can see applications available to their Host workspace.
- Can install authorized free applications where permitted.
- Must see Request instead of Purchase for paid applications.

---

# 12. TEAM MEMBER APP REQUEST SYSTEM

This is an important feature.

When a Team Member views a paid application, show a button labeled:

REQUEST

When clicked, open a request dialog.

The dialog must include:

- Application image.
- Application name.
- Application description.
- A prefilled editable text area.
- Purchase button for the Host.
- Learn More button.

### Prefilled request message

Automatically generate this message:

Dear [Host First Name],

[Team Member First Name] is requesting for you to take a look at [App Name].

Include a clickable application name linking to its AppZone detail page.

The request must be sent to the Host's notification center.

### Host request screen

When the Host opens the request, show:

- Team Member name.
- Application name.
- Application image.
- Application description.
- Monthly price.
- Request message.

Buttons:

**Purchase with the monthly price of the App**

Display the price in the button and include small print below explaining that the application renews monthly until canceled.

**Learn More**

Links to the application's detail page.

The purchase button should take the Host through a secure checkout.

After successful payment:
- Record the purchase.
- Install or enable the app for the workspace.
- Notify the requesting Team Member.
- Update the Host's application library.

If rejected:
- Notify the Team Member.
- Keep the request in the request history.

Never charge the Team Member for an application purchased by the Host.

---

# 13. STORAGE — BIZCORE CLOUD DRIVE

Build a cloud storage application inspired by Google Drive.

Storage must use Cloudflare R2.

### Account storage folder structure

When a user registers, create their account storage namespace.

Use their unique username as the top-level identifier.

Example:

`Y82jK43pW3`

Within their namespace, organize their storage into drives.

Drive naming convention:

`USD-[USERNAME]-001`

Example:

`USD-Y82jK43pW3-001`

If the user creates another drive:

`USD-Y82jK43pW3-002`

Next drive:

`USD-Y82jK43pW3-003`

Continue incrementing the drive number.

Drive numbers must be unique within the user's account.

Do not reuse a deleted drive number.

### R2 storage organization

Use a logical object-key structure such as:

`users/Y82jK43pW3/drives/USD-Y82jK43pW3-001/files/...`

Use the database to track:
- User ownership.
- Drive ownership.
- Folder hierarchy.
- File metadata.
- Storage usage.
- Sharing permissions.
- Deleted files.
- File versions.

Create the user's database records and initial drive automatically during registration.

Provisioning must be idempotent: retries must not create duplicate accounts or drives.

Use private storage by default.

### Storage navigation

Create a left-side Storage navigation area with:

- Recent Files.
- Favorites.
- My Drives.
- Shared with Me.
- Trash.

### Storage functions

Support:
- Create folder.
- Upload files.
- Download files.
- Rename.
- Move.
- Copy.
- Delete.
- Restore.
- Share.
- Search.
- Sort.
- File preview.
- File version history.

Support common formats:
- PDF.
- DOCX.
- XLSX.
- CSV.
- TXT.
- PNG.
- JPG.
- JPEG.
- ZIP.

### File previews

Allow users to preview files without downloading them whenever possible.

Provide suitable previews for:
- Images.
- PDF files.
- Wordbase documents.
- Spreadsheets.
- Text files.

### Sharing

Allow users to share files and folders with authorized Team Members.

Include:
- View permission.
- Edit permission.
- Download permission.
- Expiration date for external links.
- Revoke sharing.

Do not expose private R2 bucket URLs.

### Storage limits

Enforce the storage limits associated with the membership plan and purchased add-ons.

Display:
- Total available storage.
- Used storage.
- Remaining storage.
- Usage percentage.

Warn users when they approach their storage limit.

---

# 14. TEAM MANAGEMENT

Hosts need a dedicated team management area.

Create:
- Invite Team Member.
- Pending invitations.
- Active Team Members.
- Remove Team Member.
- Resend invitation.
- Seat usage.
- Team permissions.

### Invitation process

Host enters a Team Member's email address.

The system sends an invitation.

The recipient:
1. Opens the invitation.
2. Registers or logs into BIZCORE.
3. Accepts the invitation.
4. Joins the Host's workspace.

Validate the Host's available seat allowance before sending or accepting invitations.

### Team permissions

Allow Hosts to control access to:
- Storage.
- Calendar.
- Apps.
- Shared documents.
- Team collaboration features.

Use role-based permissions.

Do not give Team Members access to the Host's:
- Billing information.
- Payment methods.
- Subscription management.
- Private files.
- Administrative settings.

---

# 15. HELP AND SUPPORT

Create a Help and Support section.

Include:
- Frequently asked questions.
- Getting started guides.
- Account assistance.
- Billing assistance.
- Storage assistance.
- Application assistance.
- Contact support form.
- Support ticket history.

Support availability should reflect the user's membership plan.

---

# 16. USER SETTINGS

Create a complete settings area.

Sections:

**Profile**
- First name.
- Last name.
- Email.
- Profile picture.
- Username.

**Security**
- Change password.
- Two-factor authentication.
- Active sessions.
- Sign out of other devices.

**Appearance**
- Light Mode.
- Dark Mode.
- System Default.

**Notifications**
- Email notifications.
- In-app notifications.
- Team invitations.
- App requests.
- Calendar reminders.
- Billing notifications.

**Storage**
- Manage drives.
- View storage usage.

**Subscription**
- Current plan.
- Upgrade.
- Downgrade.
- Cancel.
- Manage add-ons.
- Payment history.

---

# 17. SUPER ADMIN PORTAL

Build a separate administrative portal.

Only authorized BIZCORE administrators can access it.

Use separate administrative permissions and secure authentication.

### Admin dashboard

Show:
- Total users.
- Free Members.
- Hosts.
- Team Members.
- Active subscriptions.
- Monthly recurring revenue.
- Annual recurring revenue.
- Storage consumption.
- AI usage.
- Installed applications.
- Marketplace sales.
- Pending support tickets.

### User management

Administrators can:
- Search users.
- View accounts.
- View account type.
- View subscription.
- View storage usage.
- View AI usage.
- Suspend accounts.
- Restore accounts.
- Manage account status.

Do not expose passwords or payment card details.

### Membership management

Allow administrators to:
- Create plans.
- Edit pricing.
- Change plan allowances.
- Manage add-ons.
- View subscriptions.
- Review payments.

### AppZone administration

Allow administrators to:
- Approve applications.
- Reject applications.
- Edit marketplace listings.
- Manage application developers.
- Approve featured advertisements.
- Manage featured advertising slots.
- View marketplace transactions.
- Manage commissions and payouts if applicable.

### Storage administration

Allow administrators to:
- View storage consumption.
- View drive metadata.
- Review storage errors.
- Monitor R2 operations.

Do not allow administrators to casually browse private user file contents.

### AI administration

Allow administrators to:
- Configure AI provider.
- Set model options.
- Set usage limits.
- Monitor usage.
- Monitor API costs.
- Review errors.
- Configure safety settings.

### Audit logs

Log sensitive administrative operations, account changes, billing events, and permission changes.

---

# 18. NOTIFICATIONS AND EMAIL SYSTEM

Create an in-app notification center.

Support notifications for:
- Team invitations.
- Accepted invitations.
- Application requests.
- Application approvals.
- Application rejections.
- Successful purchases.
- Subscription renewals.
- Failed payments.
- Storage warnings.
- Calendar reminders.
- Support replies.

Send appropriate transactional emails.

Provide notification preferences.

---

# 19. SECURITY AND DATA PROTECTION

Security is essential.

Implement:

- Secure password hashing.
- CSRF protection.
- XSS prevention.
- SQL injection protection.
- Rate limiting.
- Email verification.
- Two-factor authentication.
- Secure sessions.
- Role-based access control.
- Server-side authorization.
- Secure file uploads.
- File type validation.
- File size validation.
- Private R2 buckets.
- Expiring presigned URLs.
- Secure API authentication.
- Audit logs.
- Database backups.

Every API endpoint must verify that the current user has permission to access the requested resource.

Never trust a username, drive ID, file ID, Host ID, or role supplied by the browser without checking ownership and permissions on the server.

Separate data between workspaces.

A Team Member must never be able to access another Host's files simply by changing a URL or API request.

Implement appropriate privacy policies, terms of service, and account deletion workflows.

---

# 20. DATABASE DESIGN

Create a normalized database schema.

Include tables for:

- users
- profiles
- roles
- permissions
- workspaces
- workspace_members
- invitations
- plans
- subscriptions
- subscription_items
- addons
- payments
- drives
- folders
- files
- file_versions
- file_shares
- calendar_events
- calendars
- event_attendees
- applications
- application_categories
- application_installations
- application_subscriptions
- application_requests
- application_reviews
- featured_ads
- ad_campaigns
- assistant_conversations
- assistant_messages
- assistant_usage
- notifications
- support_tickets
- support_replies
- admin_users
- audit_logs

Use migrations, foreign keys, indexes, unique constraints, and appropriate deletion rules.

Ensure that user records and workspace records remain consistent.

---

# 21. DEMO MODE AND INITIAL DEMO DATA

Before launching the full application, create a working demo version.

The demo should contain:

- A sample Free Member.
- A sample Host.
- At least two sample Team Members.
- Sample files and folders.
- Sample calendar events.
- Sample Assistant conversations.
- Three mandatory applications.
- Six AppZone applications.
- Two featured advertisements.
- Sample membership plans.
- Sample application requests.

Use clearly labeled demo data.

Create a demo mode that can be tested without making real purchases.

Do not store real payment information in demo mode.

Use a simulated payment process for demonstration only.

Provide a way to reset demo data.

---

# 22. RESPONSIVE DESIGN

The website must work on:

- Desktop computers.
- Laptops.
- Tablets.
- Mobile phones.

Desktop:
- Fixed left sidebar.
- Full workspace.
- Right-side drawers where appropriate.

Tablet:
- Collapsible sidebar.
- Responsive cards.
- Adaptable tables.

Mobile:
- Compact navigation.
- Mobile menu drawer.
- Stacked cards.
- Responsive chat interface.
- Full-screen or near-full-screen application drawers.
- Touch-friendly controls.

Maintain the same BIZCORE visual identity on every device.

---

# 23. DEVELOPMENT PHASES

Do not attempt to build everything in one untested step.

Develop the application in the following phases.

### Phase 1 — Foundation
- Project setup.
- Database configuration.
- Authentication.
- Registration.
- Unique username generation.
- User roles.
- BIZCORE design system.
- Main navigation.
- Dashboard.

### Phase 2 — Storage
- Cloudflare R2 connection.
- Automatic drive creation.
- Folder management.
- Upload and download.
- File previews.
- Sharing.
- Storage limits.

### Phase 3 — Calendar
- Calendar views.
- Events.
- Recurring events.
- Reminders.
- Team calendars.

### Phase 4 — Applications
- Apps library.
- Wordbase.
- Spreadsheets.
- Notes.
- App launcher.
- Application permissions.

### Phase 5 — Assistant
- AI API integration.
- Chat interface.
- Conversation history.
- Usage tracking.
- File integration.
- Calendar integration.
- Right-side Apps drawer.

### Phase 6 — AppZone
- Marketplace.
- Application detail pages.
- Free and paid listings.
- Purchase system.
- Team Member requests.
- Featured advertisements.

### Phase 7 — Membership and Teams
- Membership plans.
- Stripe billing.
- Add-ons.
- Host workspaces.
- Invitations.
- Team permissions.

### Phase 8 — Administration
- Super Admin portal.
- User management.
- Subscription management.
- Marketplace administration.
- Storage monitoring.
- AI monitoring.
- Audit logs.

### Phase 9 — Final Testing
- Security testing.
- Payment testing.
- File upload testing.
- Permission testing.
- Mobile testing.
- Database testing.
- Performance testing.
- Error handling.
- Production deployment.

---

# 24. REQUIRED DEVELOPMENT PRACTICES

Follow these rules throughout the project.

1. Build reusable components.
2. Use clean, organized code.
3. Use database migrations.
4. Keep frontend and backend responsibilities separate.
5. Never hardcode API secrets.
6. Never trust frontend permissions.
7. Use server-side validation.
8. Make all important buttons functional.
9. Display useful error messages.
10. Include loading indicators.
11. Implement empty states.
12. Implement success notifications.
13. Test every major feature.
14. Maintain documentation.
15. Keep the application easy to update.

Do not build a mock interface and call it complete.

Do not create buttons that do nothing.

If a feature requires an external service that has not yet been connected, clearly label it as pending configuration and provide the integration instructions.

Do not substitute fake payments, fake file uploads, or fake AI responses in the production build.

---

# 25. REQUIRED DELIVERABLES

At the end of development, provide:

1. Complete source code.
2. Frontend files.
3. Backend files.
4. Database migrations.
5. Database seeders.
6. API documentation.
7. Installation instructions.
8. Environment variable example file.
9. Cloudflare R2 configuration instructions.
10. AI API configuration instructions.
11. Stripe configuration instructions.
12. Email configuration instructions.
13. Super Admin login setup.
14. Demo account credentials.
15. Production deployment instructions.
16. Backup and recovery instructions.
17. Security testing results.

The project must be deployable to a real web hosting environment.

---

# 26. FINAL INSTRUCTIONS TO THE DEVELOPMENT AI

You are acting as the lead software architect, UI/UX designer, PHP developer, JavaScript developer, database engineer, and security engineer for BIZCORE.

Take responsibility for building the complete application.

Begin by creating the project architecture, database schema, and working visual frontend.

Use the supplied BIZCORE design references as the visual direction for:
- Dashboard.
- Storage.
- Calendar.
- Apps.
- AppZone.
- Assistant.
- Right-side Apps drawer.

Maintain the official BIZCORE brand colors and sidebar navigation throughout the entire platform.

Build the application incrementally.

After each development phase:
- Explain what was completed.
- List the files created or modified.
- Explain required configurations.
- Run tests.
- Fix errors before proceeding.

Do not skip ahead while critical functionality is broken.

Do not replace requested functionality with suggestions or descriptions.

Make sensible technical decisions where details are not specified, document those decisions, and continue development without repeatedly asking unnecessary questions.

The final result should be a professional, fully functional, secure, scalable SaaS platform that can be launched commercially under the BIZCORE brand.

---

# 27. HOSTINGER DASHBOARD PREVIEW

The current first-pass preview is a standalone PHP dashboard. It is an interactive visual preview, not the finished SaaS application: its workspace content is sample data, and it has no authentication, database, file storage, real calendar, AI, or payment integrations.

## Upload to Hostinger

1. Make sure the hosting plan has PHP enabled.
2. Upload `index.php` and the complete `assets` folder into the domain's document root (usually `public_html`).
3. Open the domain in a browser. No package installation, database, or build step is needed.

The preview includes a responsive dashboard, recent-file search, a saved appearance preference, mobile navigation, and clear notices for actions that require backend services. It makes no external font or runtime requests.
