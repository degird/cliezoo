=== Cliezoo ===
Contributors: degird, rakibantor
Donate link: https://degird.com
Tags: crm, client portal, invoices, projects, time tracking
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run your client business inside WordPress: CRM, projects, tasks, files, a client portal, documents with e-signature, invoices and time.

== Description ==

**Cliezoo is a free CRM and client portal for WordPress.** Freelancers, agencies, studios and small service businesses use it to manage clients, run projects, send proposals and contracts for e-signature, track time and get invoices paid online, with no fee per user.

Your team works in a fast app at `/dash`, separate from wp-admin. Your clients sign in at the same address to a client portal, and see only what you share with them. Links you share, such as a document to sign, open without an account under `/cz`.

**What you get**

* **Leads, clients, contacts and deals** — from first talk to signed work.
* **Projects, tasks and boards** — milestones, owners, due dates and templates.
* **Files** — folders with real permissions, previews and safe sharing links.
* **Documents** — quotes, proposals and contracts, signed online.
* **Invoices and payments** — paid through your own Stripe, PayPal or Razorpay account, or by bank transfer or cash.
* **Time tracking, forms, docs, calendar and conversations.**
* **Reminders and notifications** — in the app and by email.
* **AI writing help and an MCP server for your own AI agent** — both optional, and off until an administrator sets them up.

Every free feature is in the FAQ, under "What is in the free plugin?".

**Built with care**

* No seat limits, no record limits and no trials.
* Every operation goes through a permission check on the server.
* Two-step verification, passkeys and an audit log.
* Your records stay in your own database and uploads folder. Services Cliezoo can connect to are listed under "External services".

**Cliezoo Pro**

An optional, separate add-on with more features. Cliezoo works fully without it: nothing in it is locked. See the FAQ, or [cliezoo.com/pricing](https://cliezoo.com/pricing/).

**Source code, contributing and bug reports**

The JavaScript and CSS in `build/` are compiled. Their full, human-readable source and the build tools are in this plugin (`app/`, `tools/`, `package.json`, `webpack.config.js`) and are public in the [Cliezoo repository on GitHub](https://github.com/degird/cliezoo). How to build them is under "Source code and build". Please report security problems privately to hello@degird.com.

== Installation ==

1. Install and activate Cliezoo.
2. Open **Cliezoo** in your dashboard. The setup wizard takes about a minute.
3. Share the app address with your team. They sign in there, not in wp-admin.

Cliezoo works best with pretty permalinks, but also works without them.

== Frequently Asked Questions ==

= Is Cliezoo free? =

Yes. Cliezoo is free and open source (GPLv2 or later), with no limit on users, clients, projects, invoices or anything else, and no trial. Cliezoo Pro is an optional add-on; nothing in the free plugin stops working without it.

= Who is Cliezoo for? =

For anyone who works for clients and wants their CRM, projects, proposals, contracts, invoices and client portal in one place, on their own WordPress site:

* **Freelancers** who want one client management tool for leads, projects, proposals, invoices and time tracking, instead of a stack of monthly subscriptions.
* **Agencies, studios and consultancies** (web design, development, marketing, creative and consulting teams) that share projects, files and documents with their clients.
* **Professional and service businesses** that need a secure client portal, signed contracts and online invoice payments.
* **Anyone moving off a hosted CRM or client portal** who wants a self-hosted alternative and keeps client data in their own database.

= What is in the free plugin? =

Everything below is in the free plugin, with no limit on users, clients, projects or invoices.

**CRM, leads and sales pipeline**

* Lead management with table and kanban views, sources, ratings, owners, tags, a lead score out of 100 that you can weight, and merging of duplicates.
* Lead capture from your website forms, CSV import or the REST API, and a lead turned into a client, contact and deal in one click.
* Client management with several locations, billing profiles, custom fields, notes, to-dos, an activity timeline and a list of who can access what.
* Contact management with roles, and client portal access for each contact.
* A sales pipeline with as many pipelines as you need, your own stages and win probabilities, a kanban deal board, a committed total and alerts for deals that go quiet.
* Sales reports: win rate, where leads come from, the pipeline by stage, why work was lost and how many quotes turn into work.

**Proposals, quotes, contracts and e-signature**

* A built-in document builder with blocks, pricing tables, merge fields, a template library, PDF download and print. No outside document service is needed.
* Quotes with deposits and expiry dates, proposals, and contracts with renewal reminders, each turned into an invoice, a project or a contract in one click.
* An existing contract uploaded as a PDF, or marked as signed elsewhere.
* An approval step, so a document is checked before it goes to the client.
* Online e-signature with several client signers and a countersignature: draw, type or upload a signature, confirm a signer with a code sent by email, and keep an audit certificate with timestamps and SHA-256 hashes.
* Share links with a passcode, an expiry date and an access log, and tracking of when each document is viewed, accepted and signed.

**Project management, tasks and boards**

* Projects with milestones, a team, custom fields and a budget that shows what is billable, invoiced, unbilled and left.
* Project templates that copy exactly the parts you choose.
* Task boards (kanban), table, list, calendar and "My tasks" views.
* Tasks with several assignees, priorities, checklists, subtasks, due dates, labels, estimates, attachments and recurring schedules, plus task templates and bulk editing.

**File sharing and client files**

* A file manager with nested folders, drag and drop, previews of images, PDFs, video and audio, comments on files and ZIP downloads.
* Private, protected storage with resumable uploads for large files.
* Public file and folder links with an expiry date, a passcode and download control.

**Invoicing, online payments and time tracking**

* Invoices with line items, several taxes and discounts, partial payments, credit notes, refunds, PDF copies and an online payment page in your own branding.
* Online payments through Stripe, PayPal and Razorpay with your own account, or offline payment by bank transfer, mobile banking, cheque or cash. Cliezoo takes no fee on any payment.
* Automatic invoice reminders on any schedule, multi-currency invoicing, invoice numbers with date tokens and a yearly reset, and built-in invoice designs.
* Time tracking with a live timer and manual entries, billable rates per project, member and service, estimates against actual time, and unbilled time added to an invoice in one step.

**Client portal**

* A client portal in your own branding, on your site or its own domain, with sign-in by password, magic link, two-step verification or passkey.
* You choose for each client what they see: projects, milestones, tasks, files, documents, invoices, docs, time logs and embeds.
* Clients pay invoices, accept quotes, sign contracts, upload files and message you from the portal.
* Client roles (Client Admin, Member and Viewer), and a "view as" mode to check what each person sees.

**Client communication and collaboration**

* Client conversations with internal notes, @mentions, attachments, voice notes, saved replies, reactions and scheduled sending.
* Docs: a block editor for shared pages, SOPs and wikis, exported to PDF or Markdown and shared in the portal.
* A calendar with month, week, day and agenda views, meetings, due dates and an iCal feed for your own calendar app.
* Embeds of YouTube, Vimeo, Loom, Figma, Miro, Canva, Calendly, Airtable, Notion and other web pages on clients, projects, docs and the portal.
* One-to-one emails to clients, contacts and leads, every system email editable, and an email log.
* A drag-and-drop form builder for contact forms, enquiry forms and client intake, with file uploads, consent fields, spam protection without a CAPTCHA, a block, a shortcode and a QR code. Each answer can create a lead, a client, a contact or a task.
* A reminder engine for any date on any record, with notifications in the app and by email.

**Team, security and your data**

* Unlimited team members, with Owner, Admin, Member, Contractor and Read-only roles.
* Sharing for each record, with a clear answer to who has access and why.
* Two-step verification with recovery codes, passkeys, session control, a workspace audit log and an activity history on every record.
* CSV import of clients, contacts, leads, deals, projects and invoices, CSV export of every list, and a full workspace export.
* WordPress personal-data export and erasure, safe mode for staging copies, and WordPress multisite support.

**A modern app inside WordPress**

* Global search, a command palette, saved views, advanced filters and bulk actions on every list.
* Dashboards you arrange yourself, light and dark themes, keyboard shortcuts, and an app your team can install on a phone (PWA).
* A setup wizard with presets for your kind of business, and sample data to try everything first.
* Your logo, colours and fonts on the app, the client portal, PDFs and emails.
* Translation-ready, with right-to-left language support.
* A REST API with WordPress Application Passwords, WordPress Abilities API support, and an MCP server for your own AI agent.

= Can my clients pay invoices online? =

Yes. Connect your own Stripe, PayPal or Razorpay account, and clients pay from the invoice or the client portal on the processor's own page. Card details never pass through your site, and Cliezoo takes no fee. You can also be paid by bank transfer, mobile banking, cheque or cash.

= Can clients sign proposals and contracts online? =

Yes. Clients sign with an e-signature from an email link or the client portal. Every signed document keeps an audit certificate with timestamps and SHA-256 hashes, and you can confirm each signer with a code sent by email.

= Can I bring my clients in from another tool? =

Yes. Import clients, contacts, leads, deals, projects and invoices from a CSV spreadsheet, with a check for duplicates.

= Does Cliezoo work with my theme? =

Yes. The team app and the client portal run full-screen at their own addresses, separate from your theme, so they work the same with any theme.

= Is Cliezoo translation-ready? =

Yes. Every word in the interface can be translated, and right-to-left languages are supported.

= What does Cliezoo Pro add? =

Cliezoo Pro is an optional add-on. Together, Cliezoo and Cliezoo Pro give you complete control of a client business, from the first enquiry to the last payment. Cliezoo Pro adds:

* **AI Hub and AI assistant** — your own keys for Anthropic Claude, Google Gemini, OpenAI, DeepSeek, Qwen, Perplexity, OpenRouter, an OpenAI-compatible gateway or a local model; an assistant that works with your records, AI actions on every kind of record, a knowledge index and your business's own voice.
* **Workflow automation** — triggers, conditions, waits, loops, AI steps with approval levels, ready-made recipes, run history and outgoing webhooks.
* **Recurring billing and finance** — recurring invoices, saved cards and automatic charges, payment plans, retainers, late fees, expenses, a products and services catalogue, and accounting sync with QuickBooks, Xero, FreshBooks, FreeAgent, Zoho Books and Sage.
* **More payment processors** — Square, Braintree, Authorize.net, Mollie, Paystack, Flutterwave, SSLCommerz, bKash, 2Checkout and Stripe bank debits.
* **Cloud storage and backups** — Amazon S3 and S3-compatible storage, Cloudflare R2 and Google Drive, scheduled backups, and file picking from Google Drive, Dropbox, OneDrive and Box.
* **Client experience** — booking pages for appointments, client questionnaires, a request desk with SLA timers, file proofing and approvals, client health scores, a knowledge base in the portal and client reports.
* **Team and planning** — custom roles, teams, team chat, timesheets, planning and workload, approval rules, single sign-on (SSO) and SCIM provisioning, and an IP allowlist.
* **Integrations and notifications** — Google and Microsoft calendar and mail, Zoom, Google Meet and Microsoft Teams meeting links, notifications in Slack, Microsoft Teams, SMS, WhatsApp and web push, Mailchimp, a HubSpot import, and CAPTCHA on forms.
* **Email and branding** — email through Postmark, SendGrid, Resend, Mailgun, Amazon SES, Brevo or MailBridge, open and click tracking, receiving email, an email designer, custom fonts and custom CSS.

See every Cliezoo Pro feature at [cliezoo.com](https://cliezoo.com/).

= Does Cliezoo send my data anywhere? =

Your records and files live in your own database and uploads folder. Cliezoo needs no account or service of its own and sends nothing anywhere by itself. It only connects elsewhere for the optional features an administrator sets up, such as an SMTP server, an AI provider (one of which, Revoye, is a service of Degird, Cliezoo's makers) or a payment processor. Each one is listed under "External services" below, with what is sent and when.

= Can an outside app, script or AI tool administer my site through Cliezoo? =

No. An API key made in Cliezoo (a WordPress Application Password) lets a script, Zapier or another app work with your records — leads, clients, projects, files and the rest — with what the key owner's role allows, nothing more. The same goes for AI tools that use the WordPress Abilities API or Cliezoo's MCP server.

* A Cliezoo API key, and the password of the MCP agent's own user, work only with the Cliezoo REST API (`/wp-json/cliezoo/v1/`). Any other route — including WordPress's own users, plugins, themes and settings routes — answers "403 Forbidden" to them, and they cannot sign in to XML-RPC at all. This holds even for a key made by a site administrator.
* Inside Cliezoo they cannot change passwords, two-step verification, passkeys or sessions, make or revoke API keys, invite or remove people, change roles or who can reach which records, connect or disconnect a service (a payment processor, an AI provider, a mail server), change how clients are asked to pay, erase the workspace, or change any setting. Those are refused unless the person is signed in to the app in their browser.
* An AI agent always connects as its own user, which has no wp-admin powers. Cliezoo never offers to connect one on a person's own account.

Cliezoo never installs, activates, updates or removes plugins or themes, and offers no remote control of the site.

= How do people sign in? =

On the app's sign-in page, with their WordPress username or email and password, checked by WordPress itself (`wp_authenticate()`, so security plugins that limit login attempts keep working), then the second step if two-step verification is on — or with a passkey. Before any session starts, WordPress's own `authenticate` filter runs, so a security plugin can still refuse the account. Cliezoo has no passwordless sign-in by email link. Accepting an invitation never signs anybody in: it turns the membership on, and the person then signs in with their password. Password resets run WordPress's own `lostpassword_post`, `allow_password_reset` and `validate_password_reset` hooks.

Cliezoo only creates a WordPress account when a signed-in owner, admin or permitted team member invites somebody by email (or sets up the AI agent's own user), and only with one of its own roles (`cliezoo_member`, `cliezoo_client`), which have no wp-admin powers. Nobody can register themselves.

= Where are uploaded files kept, and which files are allowed? =

In your uploads folder, in a folder named `cliezoo` (found with `wp_upload_dir()`), protected from direct access with deny rules for Apache and IIS and served only through permission-checked downloads. Stored files have random names. On nginx, add a rule that denies that folder; Setup Health tells you if it is reachable. Pictures for your branding go to the Media Library.

Documents, images, audio and video, design files and fonts are allowed. Archives (zip, rar, 7z, tar, gz…) and code (PHP, scripts, programs) are never accepted, and nothing is written before it is checked: a file's type is checked when the upload starts, and every chunk is checked before it is stored (together with the end of the chunk before it). Word, Excel, PowerPoint, OpenDocument and similar documents, and SVG pictures, are uploaded in one piece (up to 25 MB, or less if the server allows less) and checked in memory first: every file inside a document is decompressed and read, and an SVG is cleaned of scripts, before anything is written. Files sent with a website form or a payment receipt are checked the same way before any copy is made. Other files, such as large videos, upload in resumable 5 MB chunks.

= How much can I export at once? =

A CSV export of a list is built in your browser, so it exports the first 5,000 rows and tells you if it stopped there. Filter the list for more, or export the whole workspace from Settings → Your data.

= Will it work with my cache plugin? =

Yes. The app tells caches to leave it alone, and Setup Health checks that they listen.

= What happens to my data when I delete the plugin? =

Deleting Cliezoo always removes what is only temporary: its transients, its scheduled background jobs and its caches. Your records stay unless you first switch on "Delete all Cliezoo data when the plugin is deleted" in Settings → Site and data. With that switch on, deleting the plugin removes every Cliezoo table, setting, user setting, role and capability and the private files folder, on every site of a network. The switch is off by default, so a plugin deleted by mistake never takes your records with it.

= How do I re-key encrypted secrets? =

Secrets (such as two-step verification keys and payment processor keys) are encrypted with a key from `CLIEZOO_ENCRYPTION_KEY` in wp-config.php, or, without it, with one derived from your WordPress salts. If you add or change `CLIEZOO_ENCRYPTION_KEY`, or your salts change, run `wp cliezoo rekey` with the old key material (`--from=salts`, `--old-key=…`, or `--old-auth-key=… --old-secure-auth-key=…`). `wp cliezoo rekey --dry-run` shows what would change first.

= Can nginx serve private files itself? =

Yes. Set the storage setting `x_sendfile` to `x-accel-redirect`, and `x_accel_location` to an `internal` location in your nginx configuration that maps to Cliezoo's private folder (or use the `cliezoo_x_accel_location` filter). Without a location, files are streamed through PHP, which works everywhere. Apache and LiteSpeed can use `x-sendfile` instead.

= Does Cliezoo load avatars from Gravatar? =

No. People without a picture of their own are shown with their initials, so no avatar is requested from an outside service.

== Credits ==

The typefaces offered in Settings → Branding ship inside the plugin and are never loaded from another server: Inter, Open Sans, Roboto, Google Sans, Roboto Mono, Rubik, JetBrains Mono, Montserrat, Arimo and DM Sans, each under the SIL Open Font License 1.1 (packaged by Fontsource). Their licences are in `licenses/fonts/`. PDFs are written by Cliezoo's own PDF library in `lib/pdf/`, with the Noto Sans, Noto Sans Bengali, Noto Naskh Arabic and Noto Sans Mono fonts (SIL Open Font License 1.1, in `lib/pdf/fonts/OFL.txt`).

== External services ==

Cliezoo needs no account or service of its own: no tracking, no analytics and no licence check, and it works without connecting anywhere. The connections below happen only when an administrator turns the feature on, or when a person uses it.

**SMTP mail server (optional, off by default)**

Without this, Cliezoo sends email through WordPress (`wp_mail`) and your host's mail setup. An administrator can instead send the site's email through an SMTP server of their choice in Settings → Email (usually the host's or the email provider's). Once it is switched on, every email the site sends through `wp_mail` goes to that server: the sender, recipients, subject, message body and attachments, along with the SMTP username and password the administrator entered (the password is stored encrypted). The "Try the mail server" button connects to the server to check the settings, without sending an email.

The SMTP provider is chosen by the site owner, and their terms and privacy policy apply. For two common providers:

* Gmail / Google Workspace (smtp.gmail.com), by Google: [Google Terms of Service](https://policies.google.com/terms), [Google Privacy Policy](https://policies.google.com/privacy).
* Amazon SES (`email-smtp.<region>.amazonaws.com`, for example email-smtp.eu-west-1.amazonaws.com), by Amazon Web Services: [AWS Service Terms](https://aws.amazon.com/service-terms/), [AWS Privacy Notice](https://aws.amazon.com/privacy/).

**DNS lookups for the sending domain (on request)**

When an administrator clicks the check for the domain email is sent from, Cliezoo asks your server's own DNS resolver for that domain's public SPF, DKIM and DMARC records. Only the domain name is looked up. It is not sent to any service of ours.

**Portal custom domain check (optional)**

If an administrator gives the client portal its own domain and clicks "Verify", Cliezoo makes one HTTPS request to that domain, to confirm it points at this site. The request carries no personal data, only a fixed check parameter. The domain is the administrator's own.

**AI writing help (optional, off by default)**

AI is off until an administrator turns it on and connects a provider in Settings → AI. When somebody on your team then uses a helper — rewrite, shorten, translate, summarise, draft a reply and the others — Cliezoo sends the text they chose to that provider, and for a summary, a reply or a task description also the record and its conversation as that person is allowed to see them. For a file, that includes the words in it: PDFs and Word, Excel and PowerPoint files are read on your own server first, and only their text (never the file itself) goes with the request. Nothing is sent until somebody asks. Administrators can switch AI off in parts of the workspace or for roles, have names, email addresses, phone numbers and amounts replaced before anything is sent, and choose whether the text of each request is kept in the AI log. It goes to one of:

* WordPress AI (Connectors): the AI service chosen in WordPress's own Settings → Connectors (for example Anthropic, Google or OpenAI), through WordPress's own AI client. That service's own terms and privacy policy apply, as set up in WordPress.
* Revoye (api.revoye.com), an AI service by Degird, the makers of Cliezoo, used only when an administrator adds a Revoye key in Cliezoo's AI settings. Every request carries that key, so Revoye knows whose account it is. While a request is still being answered, Cliezoo asks Revoye once a minute whether it is done. An administrator can point Revoye requests at another HTTPS address in the same settings (the key must then be entered again); requests and the key then go there instead. [Terms of Service](https://revoye.com/terms-of-service), [Privacy Policy](https://revoye.com/privacy-policy).

**Payment processors (optional, off by default)**

Payment processors are off until an administrator connects one in Settings → Payments, with the business's own keys (or, for PayPal by email, its own PayPal address). Cliezoo then contacts only that business's own account there, and only when somebody acts: when the keys are saved (to check they work), when a client presses a pay button on an invoice (to start the payment), when the processor calls back to say what happened, and when somebody on your team refunds a payment taken through it. No card details are ever typed into, or pass through, your site: the client pays on the processor's own page. What is sent is the amount, the currency, the invoice number and a short description of it, a reference Cliezoo made up, the addresses on your site to return the client to afterwards, and, for Stripe and Razorpay, the short business name to show on the client's statement; a refund sends the processor's own id for the payment, the amount, and the reason if one was typed (PayPal shows that reason to the client).

* Stripe (api.stripe.com). [Terms of Service](https://stripe.com/legal/ssa), [Privacy Policy](https://stripe.com/privacy).
* PayPal (api-m.paypal.com, and api-m.sandbox.paypal.com in test mode). [User Agreement](https://www.paypal.com/legalhub/useragreement-full), [Privacy Statement](https://www.paypal.com/legalhub/privacy-full).
* PayPal by email (www.paypal.com, and www.sandbox.paypal.com in test mode). The client is sent to PayPal's own checkout with the business's PayPal address, the amount, the currency and the reference. When PayPal sends its payment note back, Cliezoo sends that note to ipnpb.paypal.com (ipnpb.sandbox.paypal.com in test mode), unchanged, so PayPal can confirm it sent it. [User Agreement](https://www.paypal.com/legalhub/useragreement-full), [Privacy Statement](https://www.paypal.com/legalhub/privacy-full).
* Razorpay (api.razorpay.com). [Terms](https://razorpay.com/terms/), [Privacy Policy](https://razorpay.com/privacy/).

Being paid by bank transfer, mobile banking, cheque or cash needs no processor and contacts nobody: you write down how to pay, and Cliezoo shows it.

**Links and embedded pages (when a team member adds one)**

When somebody on your team adds a link or an embed (a video, a design file, a board, a calendar or any web page) to a folder, a client, a project, a doc or the portal, Cliezoo asks that address — once, from your server — whether it can be shown inside another site and what it is called, so it can show a warning or a preview card. For addresses from providers WordPress already knows, it asks the provider's oEmbed service, as WordPress itself does when you paste such a link into a post. The request contains only the address; nothing about your clients or your work is sent. Nothing is asked of any site until somebody adds an address from it. A preview card shows the page's own picture and icon, which the viewer's browser loads from that site.

The embedded page is then shown in a frame, loaded by the viewer's browser from the site it belongs to, so that site's own terms and privacy policy apply to it. Cliezoo offers ready-made embeds for these providers (YouTube embeds use youtube-nocookie.com; a Calendly embed also tells Calendly your site's domain name, and a Figma embed names Cliezoo as the embedding app, as those services ask):

* YouTube: [Terms](https://www.youtube.com/t/terms), [Privacy](https://policies.google.com/privacy). Google Docs, Calendar and Looker Studio: [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy).
* Vimeo: [Terms](https://vimeo.com/terms), [Privacy](https://vimeo.com/privacy). Loom: [Terms](https://www.atlassian.com/legal/cloud-terms-of-service), [Privacy](https://www.atlassian.com/legal/privacy-policy).
* Figma: [Terms](https://www.figma.com/legal/tos/), [Privacy](https://www.figma.com/legal/privacy/). Miro: [Terms](https://miro.com/legal/terms-of-service/), [Privacy](https://miro.com/legal/privacy-policy/). Canva: [Terms](https://www.canva.com/policies/terms-of-use/), [Privacy](https://www.canva.com/policies/privacy-policy/).
* Calendly: [Terms](https://calendly.com/legal/customer-terms-conditions), [Privacy](https://calendly.com/legal/privacy-notice). Airtable: [Terms](https://www.airtable.com/company/tos), [Privacy](https://www.airtable.com/company/privacy). Notion: [Terms](https://www.notion.com/terms), [Privacy](https://www.notion.so/notion/Privacy-Policy-3468d120cf614d4c9014c09f6adc9091).

**Help centre and pricing links (team members only, on click)**

The account menu's "Help centre" item and the help links beside settings and features open the Cliezoo documentation at [cliezoo.com/docs](https://cliezoo.com/docs/), and the upgrade buttons open [cliezoo.com/pricing](https://cliezoo.com/pricing/), each in a new browser tab. Nothing is sent until a team member clicks one, and then only what any browser sends when it opens a web page. Clients using the portal never see them.

**Requests to your own site**

Setup Health sends requests to your own site only, to check that background jobs, the app address, private files and caching work.

**Requests that come in**

Cliezoo itself contacts nobody for these, but they are worth knowing about: a payment processor you connected calls your site back to report a payment; a website form or lead form you placed sends its answers to your site; and an API key or AI agent you set up works with your records through your site's REST API.

**"Powered by Cliezoo"**

Cliezoo shows no credit or link on your public pages, the client portal, PDFs or emails by default. An administrator can choose to show a plain-text "Powered by Cliezoo", with no link, in Settings → General.

== Source code and build ==

The complete, human-readable source code of Cliezoo, including the source of every compiled JavaScript and CSS file in `build/`, ships inside this plugin, with everything needed to rebuild it: nothing has to be downloaded from anywhere else to read, study, change or rebuild it. The same source is public on GitHub, for reading, forking and bug reports:

[https://github.com/degird/cliezoo](https://github.com/degird/cliezoo)

In the plugin:

* `app/` — the TypeScript/React and CSS source of every file in `build/`.
* `package.json` — the build tools and libraries (the GitHub repository also has `package-lock.json`, with the exact versions used).
* `webpack.config.js` and `postcss.config.js` — the build configuration.
* `tools/` — the build helper scripts.
* `composer.json` and `composer.lock` — the PHP libraries (see below).

The bundles are minified only, never obfuscated, and each compiled file starts with a comment naming its source.

**Where each compiled file comes from**

* `build/*.js`, `build/*.css` and `build/chunks/*.js` are built from `app/`: `app/shell` (the app's frame, settings and sign-in screens), `app/modules` (one folder per area: leads, clients, contacts, deals, projects, boards, milestones, files, documents, invoices, time, forms, docs, calendar, conversations, emails, embeds, portal, reports and the rest), `app/packages` (shared data, UI and app code), `app/public` (public pages: sharing links, signing, paying, forms), `app/blocks` (the block editor's blocks), `app/embed` (the small script that sizes an embedded form on your own website) and `app/styles` (CSS). Third-party libraries from npm are bundled into them (see below).
* `build/aria-locales/*.js` hold the built-in interface strings of React Aria (for example "Clear search") in each language. They are not minified: they are written out formatted and readable. They are generated from the `react-aria-components` npm package (Apache-2.0, source: [github.com/adobe/react-spectrum](https://github.com/adobe/react-spectrum)) by `tools/scripts/aria-locales.js`; the bundles carry only English, through the webpack loader `tools/webpack/aria-english-only.js`.
* `build/fonts/*.woff2` are the typefaces listed under Credits, from their `@fontsource-variable/*` npm packages.

**Rebuilding**

You need Node.js 20 or newer and npm. In the plugin's folder (`wp-content/plugins/cliezoo`), or in a clone of the repository:

1. `npm install` (or `npm ci` in the repository, which has `package-lock.json`) — installs the build tools and the libraries listed in `package.json`.
2. `npm run build` — runs webpack through `@wordpress/scripts` (configured in `webpack.config.js` and `postcss.config.js`), then `tools/scripts/aria-locales.js`, and writes a fresh `build/`.

`npm run dev` rebuilds on every change while you work. The PHP libraries are installed with `composer install` and `composer prefix-vendor`.

**Third-party libraries in the bundles**

All are open source and installed from npm, where each one's source is published:

* React and React DOM — [github.com/facebook/react](https://github.com/facebook/react)
* React Aria Components (Adobe) — [github.com/adobe/react-spectrum](https://github.com/adobe/react-spectrum)
* TanStack Query, Router, Table and Virtual — [github.com/TanStack](https://github.com/TanStack)
* Tiptap (rich-text editor) — [github.com/ueberdosis/tiptap](https://github.com/ueberdosis/tiptap); ProseMirror — [github.com/ProseMirror](https://github.com/ProseMirror)
* highlight.js — [github.com/highlightjs/highlight.js](https://github.com/highlightjs/highlight.js); lowlight — [github.com/wooorm/lowlight](https://github.com/wooorm/lowlight)
* React Hook Form and its resolvers — [github.com/react-hook-form/react-hook-form](https://github.com/react-hook-form/react-hook-form)
* Zod — [github.com/colinhacks/zod](https://github.com/colinhacks/zod)
* Zustand — [github.com/pmndrs/zustand](https://github.com/pmndrs/zustand)
* date-fns and @date-fns/tz — [github.com/date-fns/date-fns](https://github.com/date-fns/date-fns)
* DOMPurify — [github.com/cure53/DOMPurify](https://github.com/cure53/DOMPurify)
* Lucide icons — [github.com/lucide-icons/lucide](https://github.com/lucide-icons/lucide)
* qrcode-generator (QR codes for two-step verification and payments) — [github.com/kazuhikoarase/qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator)
* SimpleWebAuthn browser (passkeys) — [simplewebauthn.dev](https://simplewebauthn.dev/)
* Fontsource typefaces — [fontsource.org](https://fontsource.org/)
* WordPress packages (@wordpress/*), loaded from WordPress itself where it provides them — [github.com/WordPress/gutenberg](https://github.com/WordPress/gutenberg)

The PHP libraries ship as readable source, installed with Composer (`composer.json`). Action Scheduler is in `vendor/`; its source: [github.com/woocommerce/action-scheduler](https://github.com/woocommerce/action-scheduler). WebAuthn is in `vendor-prefixed/`, renamed into the plugin's own namespace with Strauss so it cannot clash with another plugin's copy; its source: [github.com/lbuchs/WebAuthn](https://github.com/lbuchs/WebAuthn). The PDF library in `lib/pdf/` is Cliezoo's own, in plain PHP.

== Screenshots ==

1. Dashboard: your key numbers, business health, money in and out and how old the debt is, for the period you pick.
2. The AI assistant (Pro): ask about any record in plain words; it drafts the work and asks before it changes anything.
3. Settings → External AI agents: connect your own AI tool through MCP, choose exactly what it may do, and see everything it has done.
4. Deals: a pipeline from first enquiry to signed, with totals, likely value and the deals the team has committed to.
5. A client: details, health, key figures and the team on it, with contacts, projects, deals, documents and files a tab away.
6. Leads: where each one stands and where it came from, turned into a client in one step.
7. A project: milestones, tasks, owners, due dates and progress in one overview.
8. Boards: drag tasks between columns, with owners, due dates and checklists on every card.
9. Documents: proposals and contracts from templates, signed online with an e-signature and a signing certificate.
10. Invoices: line items, taxes and discounts, a PDF copy, reminders and online payment.
11. Time tracking: a timer and timesheets, with billable time turned into invoice lines.
12. Calendar: meetings, due dates and milestones in one place, with an iCal feed for your own calendar app.
13. The public booking page (Pro): clients pick a day and a time, in their own time zone, and the meeting lands in your calendar.
14. Forms: build a form for your website or for one client, with the answers kept on the client.
15. The client portal: your clients see their projects, files, documents and invoices, and pay, sign and answer there.
16. Conversations: talk with your clients and your team on each record, with internal notes, files and AI writing help.

== Changelog ==

= 1.0.6 =
* Fixed: somebody who may see only their own leads could be shown leads of theirs that are deleted, closed or were spoken to lately in the list of leads nobody has rung back. In the same way, the invoice totals could count drafts, void and deleted invoices of theirs. What a person may see is now always one condition of its own in a query.
* Fixed: revenue by month showed a row for each named invoice instead of one row for the month.
* Fixed: on SQLite, which WordPress Playground uses, only the first client, project or invoice could be saved, and reports by month and search gave a database error.
* The text of database queries is fixed, with a placeholder for every value, table and column. Lists that depend on what a person may see and on filters are read in one place.

= 1.0.5 =
* Activation does far less work, and never keeps one request busy for long: on a very slow server it stops after a few seconds and goes on by itself with the next page that is opened. On a large network, sites that activation had no time for are set up the first time they are opened.
* Every database query is prepared by WordPress where it is run, with table and column names bound as identifiers (`%i`) and every id in a list bound by its own placeholder.
* The class that takes payments through Stripe is renamed: it is Cliezoo's own code, not Stripe's PHP library, which Cliezoo does not include.
* The readme says more clearly where the source of the compiled files is.

= 1.0.4 =
* The plugin zip is built with plain file permissions, and the build checks that the readme and the plugin's headers can be read from it.
* The readme uses the plugin's own name, has a shorter description, and says correctly where clients sign in (`/dash`; `/cz` is for shared links). No change to how the plugin works.

= 1.0.3 =
* Security: the working files made while a PDF is digitally sealed have long random names (128 bits) in Cliezoo's private folder, are readable only by the web server's own user, and are deleted straight after, even when sealing fails. Nothing falls back to the system's temporary folder. The folder for a PDF attached to an email has a long random name too.
* Activation and updates check that every database table was really created before recording it as done. A table the database refused is tried again automatically a few minutes later, nothing is printed during activation, and administrators see a notice naming the tables (and the database's own error) until they are created. `wp cliezoo migrate` reports such tables as an error.

= 1.0.2 =
* Security: sign-in links by email ("magic links") are removed. People sign in with their password, checked by WordPress's own `wp_authenticate()`, then two-step verification when it is on, or with a passkey.
* Security: accepting an invitation no longer signs anybody in. It turns the membership on and sends the person to the sign-in page with their address filled in.
* Security: every sign-in, passkeys included, runs through WordPress's own `authenticate` filter before the session starts, and password resets run WordPress's own reset hooks, so security plugins can refuse them.
* Security: an API key made in Cliezoo, and the MCP agent's password, work only with the Cliezoo REST API: every other REST route (WordPress users, plugins, themes, settings…) refuses them, and they cannot sign in to XML-RPC. The MCP agent always connects as its own user, made with a Cliezoo role that has no wp-admin powers, and is never connected on a person's own account.
* Security: how clients are asked to pay, who is on a project, portal settings, approving portal colleagues and a portal account's role can only be changed in the app, never through an API key or an agent.
* Security: a public form no longer switches the WordPress user to the form's owner while it saves the answers.
* Security: archives (zip, rar, 7z, tar, gz…) can no longer be uploaded, and nothing is written before it is checked: a file's type before the upload starts, every chunk before it is stored (with the end of the chunk before it), and Word, Excel, OpenDocument and similar documents and SVG pictures whole, in memory, before any of them is written. Files sent with website forms and payment receipts are checked before any copy is made.
* Security: stored files, upload parts and import folders have random names that cannot be worked out from a record's id.
* The app's addresses (/dash and /cz) never take over a page, post or address that already exists: on activation a taken address moves to a free one (an administrator is told which), and a page made later never gets one of them as its slug.
* Private files for new sites are kept in `uploads/cliezoo`; sites that already have `uploads/cliezoo-private` keep it. The `CLIEZOO_PRIVATE_DIR` setting, which could point outside the site, is removed, and the private folder no longer holds a PHP file.
* The "Powered by Cliezoo" credit, when an administrator turns it on, is plain words with no link, in emails too.
* The plugin carries the source of its compiled files again (`app/`, `tools/`, `package.json`, the webpack configuration), as well as linking the public repository, and the React Aria language files are written out readable instead of minified.
* The readme describes every external service more fully. The InVision embed is removed (the service closed), and a Calendly embed no longer hides Calendly's own privacy notice.

= 1.0.1 =
* Cliezoo now runs on servers without PHP's sodium extension, including WordPress Playground and the live preview on WordPress.org. Where the extension is missing, secrets are encrypted with the copy of sodium_compat that ships with WordPress: the same algorithms and the same keys, so nothing saved before needs to change.

= 1.0.0 =
* The full Cliezoo: deals, projects, tasks and boards, documents with e-signature, invoices and payments, time tracking, forms, docs, calendar, conversations, the client portal, AI writing help and an MCP server for your own AI agent.
* Security: nothing reached with an API key, the Abilities API or the MCP server can administer the site — sign-in, people, roles, access, connected services and settings change only in the app, signed in.
* Accepting an invitation never changes the password of an account that already existed.
* Files handed to nginx (X-Accel-Redirect) use a configured internal location, so subdirectory installs and moved folders work.
* The "Powered by Cliezoo" credit, when an administrator turns it on, is plain words with no link.
* Action Scheduler updated to 4.2.0.
* Every compiled file names where its source is; the readme documents every external service.

= 0.1.2 =
* The source code is published in the [Cliezoo repository on GitHub](https://github.com/degird/cliezoo), and the readme links to it.
* The plugin zip no longer carries the source and build tools: they live in the repository.

= 0.1.1 =
* Security and compatibility fixes.

= 0.1.0 =
* First release.

== Upgrade Notice ==

= 1.0.6 =
Fixes which leads and invoice totals are shown to people who may see only their own records, and simplifies the database queries. Recommended for everyone.

= 1.0.5 =
Faster activation, which continues by itself on very slow servers, and stricter database queries. Recommended for everyone.

= 1.0.4 =
A cleaner plugin package and readme. No change to how the plugin works.

= 1.0.3 =
Safer temporary files while sealing PDFs, and database tables are checked after they are created. Recommended for everyone.

= 1.0.2 =
Security: no more email sign-in links, invitations no longer sign in, API keys and the MCP agent reach only the Cliezoo API, and archives and code are never written. Recommended for everyone.

= 1.0.1 =
Runs on servers without PHP's sodium extension, such as WordPress Playground.

= 1.0.0 =
The full Cliezoo, with security fixes. Recommended for everyone.

= 0.1.2 =
Documentation of the source code. No change to how the plugin works.
