=== Cliezoo ===
Contributors: degird
Donate link: https://degird.com
Tags: crm, clients, contacts, leads, client management
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A simple client manager inside WordPress: leads, clients, contacts and files, with a home dashboard and an inbox for your team.

== Description ==

Cliezoo keeps the people you work with in one place, on your own site, with your own data.

Your team works in a fast app at `/dash`, separate from wp-admin, with a sidebar, search and a command palette (Ctrl/⌘ K).

**What you get**

* **Home** — a dashboard of what needs your attention today: your reminders, recent records and the numbers you choose.
* **Inbox** — notifications in the app and by email, with quiet hours and a daily digest.
* **Leads** — capture who might become a client, see where each one stands, and turn a lead into a client in one step.
* **Clients** — companies and people you work for, with notes, to-dos, activity, custom fields and their own files.
* **Contacts** — the people at each client, with their details and history.
* **Files** — folders and files with real permissions, previews and safe sharing links.

**Built with care**

* Nothing is capped: no seat limits, no record limits and no trials.
* Every operation goes through a permission check on the server.
* Two-step verification, passkeys, session control and an audit log.
* Stored secrets are encrypted with libsodium.
* Your records stay in your own database and uploads folder.

**Source code and bug reports**

The complete, human-readable source code of everything this plugin has compiled ships inside the plugin itself (the `app/` folder), with the build tools and instructions: see "Source code and build" below. The same source is public on GitHub: https://github.com/degird/cliezoo . Bug reports and ideas are welcome in the plugin's support forum on WordPress.org.

Please report security problems privately to hello@degird.com, not in a public forum.

== Installation ==

1. Install and activate Cliezoo.
2. Open **Cliezoo** in your dashboard. The setup wizard takes about a minute.
3. Share the app address with your team. They sign in there, not in wp-admin.

Cliezoo works best with pretty permalinks, but also works without them.

== Frequently Asked Questions ==

= Does Cliezoo send my data anywhere? =

Your leads, clients, contacts and files live in your own database and uploads folder, and Cliezoo sends them to no service of its own. It only connects elsewhere for the optional features an administrator sets up, such as an SMTP server for email. Each one is listed under "External services" below.

= Can an outside app or script administer my site through Cliezoo? =

No. An API key made in Cliezoo (a WordPress Application Password) lets a script, Zapier or another app work with your leads, clients, contacts and files, with what the key owner's role allows — nothing more.

* It works only with the Cliezoo REST API (`/wp-json/cliezoo/v1/`). Any other route — including WordPress's own users, plugins, themes and settings routes — answers "403 Forbidden" to it, and it cannot sign in to XML-RPC at all. This holds even for a key made by a site administrator.
* Inside the Cliezoo API it cannot change passwords, two-step verification, passkeys or sessions, invite or remove people, change roles or who can reach which records, or change any setting: those are refused unless the person is signed in to the app in their browser. The same applies to AI tools that use the WordPress Abilities API.
* Keys are made and revoked only by the signed-in person, in the app, and each can be revoked at any time.

Cliezoo never installs, activates, updates or removes plugins or themes, and offers no remote control of the site.

= How do people sign in? =

On the app's sign-in page, with their WordPress username or email and password, checked by WordPress itself (`wp_authenticate()`, so security plugins that limit login attempts keep working), then the second step if two-step verification is on — or with a passkey. Cliezoo has no passwordless sign-in by email link. Accepting an invitation never signs anybody in: it turns the membership on, and the person then signs in with their password.

Cliezoo only creates a WordPress account when a signed-in owner, admin or permitted team member invites somebody by email, and only with one of its own two roles (`cliezoo_member`, `cliezoo_client`), which have no wp-admin powers. Nobody can register themselves.

= Where are uploaded files kept, and which files are allowed? =

In your uploads folder, in a folder named `cliezoo` (found with `wp_upload_dir()`), protected from direct access with deny rules for Apache and IIS and served only through permission-checked downloads. On nginx, add a rule that denies that folder; Setup Health tells you if it is reachable.

Documents, images, audio and video, design files and fonts are allowed. Archives (zip, rar, 7z, tar, gz…) and code (PHP, scripts, programs) are never accepted, and nothing is written before it is checked: the file's type is checked when the upload starts, and every chunk is checked before it is stored (together with the end of the chunk before it). Word, Excel, PowerPoint, OpenDocument and similar documents are ZIP files inside, with compressed contents, so they are uploaded in one piece (up to 25 MB, or less if the server allows less) and opened in memory first: every file in them is decompressed and read, and the document is refused, without anything being written, if it holds code, macros or another archive. Other files, such as large videos, still upload in resumable 5 MB chunks.

= How much can I export at once? =

A CSV export is built in your browser, so it exports the first 5,000 rows of the list and tells you if it stopped there. Filter the list for more.

= Will it work with my cache plugin? =

Yes. The app tells caches to leave it alone, and Setup Health checks that they listen.

= What happens to my data when I delete the plugin? =

Deleting Cliezoo always removes what is only temporary: its transients, its scheduled background jobs and its caches. Your records stay unless you first switch on "Delete all Cliezoo data when the plugin is deleted" in Settings → Site and data. With that switch on, deleting the plugin removes every Cliezoo table, setting, user setting, role and capability and the private files folder, on every site of a network. The switch is off by default, so a plugin deleted by mistake never takes your records with it.

= How do I re-key encrypted secrets? =

Secrets (such as two-step verification keys) are encrypted with a key from `CLIEZOO_ENCRYPTION_KEY` in wp-config.php, or, without it, with one derived from your WordPress salts. If you add or change `CLIEZOO_ENCRYPTION_KEY`, or your salts change, run `wp cliezoo rekey` with the old key material (`--from=salts`, `--old-key=…`, or `--old-auth-key=… --old-secure-auth-key=…`). `wp cliezoo rekey --dry-run` shows what would change first.

= Does Cliezoo load avatars from Gravatar? =

No. People without a picture of their own are shown with their initials, so no avatar is requested from an outside service.

== External services ==

Cliezoo has no service of its own: no account, no tracking, no analytics and no licence check. It works without connecting anywhere. The connections below happen only when an administrator turns the feature on, or when a person clicks it.

**SMTP mail server (optional, off by default)**

What it is and what it is for: without this, Cliezoo sends email through WordPress (`wp_mail`) and your host's mail setup, and connects to nothing. An administrator can instead send the site's email through an SMTP mail server of their own choosing, in Settings → Email, by typing in that server's address, port, username and password. Cliezoo does not suggest, prefill or default to any provider: the server is whatever the administrator enters (usually their host's or their email provider's).

What is sent and when: once it is switched on, every email the site sends through `wp_mail` is handed to that server when it is sent — the sender, recipients, subject, message body and attachments — together with the SMTP username and password the administrator entered (the password is stored encrypted). The "Try the mail server" button, when clicked, connects to the server and signs in to check the settings, without sending an email.

Terms and privacy: the mail server belongs to the provider the administrator chose, so that provider's own terms of service and privacy policy apply. For example, if you choose Google's SMTP server for Gmail or Google Workspace, Google's [Terms of Service](https://policies.google.com/terms) and [Privacy Policy](https://policies.google.com/privacy) apply; if you choose Amazon SES, the [AWS Service Terms](https://aws.amazon.com/service-terms/) and [AWS Privacy Notice](https://aws.amazon.com/privacy/) apply.

**DNS lookups for the sending domain (on request)**

When an administrator clicks the check for the domain email is sent from, Cliezoo asks your server's own DNS resolver for that domain's public SPF, DKIM and DMARC records. Only the domain name is looked up. It is not sent to any service of ours.

**Portal custom domain check (optional)**

If an administrator gives the client portal its own domain and clicks "Verify", Cliezoo makes one HTTPS request to that domain, to confirm it points at this site. The request carries no personal data, only a fixed check parameter. The domain is the administrator's own.

**Help centre link (team members only, on click)**

The account menu has a "Help centre" item that opens the Cliezoo documentation at https://cliezoo.com/docs/ in a new browser tab. It is a plain link: the plugin itself sends nothing. Only when a team member clicks it does their browser open that page, sending what any browser sends when it opens a web page (such as its IP address and user agent). Clients never see it. The documentation is provided by Degird, the plugin's author: [Terms of Service](https://degird.com/terms/), [Privacy Policy](https://degird.com/privacy/).

**Passkeys and two-step verification (no outside service)**

Passkeys and two-step verification work entirely between the person's browser or device and your own site, and contact no outside service. The bundled PHP WebAuthn library (`vendor-prefixed/lbuchs/webauthn`) contains a function, `queryFidoMetaDataService()`, that can download certificates from the FIDO Alliance (mds.fidoalliance.org). Cliezoo never calls it, so no request is ever made to the FIDO Alliance. The QR code for two-step verification is drawn in the browser by a bundled library, not by an outside QR service.

**Requests to your own site**

Setup Health sends requests to your own site only, to check that background jobs, the app address, private files and caching work.

**"Powered by Cliezoo"**

Cliezoo shows no credit or link on your public pages, the client portal or emails by default. An administrator can choose to show a plain-text "Powered by Cliezoo" in Settings → General.

== Source code and build ==

The complete source code is included in this plugin. Nothing has to be downloaded from anywhere else to read, study, change or rebuild it.

It is also published, for reading, forking and bug reports, in the public GitHub repository https://github.com/degird/cliezoo (the `app/` folder there is the same source as here).

Everything in the `build/` folder is compiled (minified) with webpack. Its human-readable source, and every file needed to build it, ship in this plugin beside it:

* `app/` — the TypeScript/React and CSS source of every file in `build/`.
* `package.json` and `package-lock.json` — the build tools and libraries, at the exact versions used.
* `webpack.config.js` and `postcss.config.js` — the build configuration.
* `tools/` — the build helper scripts.
* `composer.json` and `composer.lock` — the PHP libraries (see below).

The bundles are minified only, never obfuscated, and each compiled file starts with a comment saying that its source is in this plugin's `app/` folder.

**Where each compiled file comes from**

* `build/app.js`, `build/data.js`, `build/ui.js`, `build/chunks/*.js` and `build/ui.css` (with `build/ui-rtl.css`) are built from `app/packages` (the shared data, UI and app code: `app/packages/data/index.ts`, `app/packages/ui/index.ts` and `app/packages/app/index.tsx` are the entry points), `app/shell` (the app's screens and settings), `app/modules` (leads, clients, contacts, files) and `app/styles` (CSS).
* `build/public.js` and `build/public.css` (with `build/public-rtl.css`) are built from `app/public` (the public share and unsubscribe pages; entry point `app/public/index.tsx`).
* `build/*.asset.php` list each bundle's WordPress script dependencies; webpack writes them.
* `build/aria-locales/*.js` hold the built-in interface strings of React Aria (for example "Clear search") in each language. They are not minified: they are written out formatted and readable. They are generated from the `react-aria` npm package (Apache-2.0, source: https://github.com/adobe/react-spectrum , strings in `node_modules/react-aria/dist/private/intl/` after `npm ci`) by `tools/scripts/aria-locales.js`; the bundles themselves carry only English, through the loader `tools/webpack/aria-english-only.js`.
* `build/fonts/*.woff2` is the Inter font, copied from the `@fontsource-variable/inter` npm package.

Third-party libraries from npm are bundled into these files (listed below).

**Rebuilding**

You need Node.js 20 or newer and npm. In the plugin's folder (`wp-content/plugins/cliezoo`):

1. `npm ci` — installs the build tools and the libraries listed in `package.json`, at the exact versions in `package-lock.json`, into `node_modules/`.
2. `npm run build` — runs webpack through `@wordpress/scripts` (configured in `webpack.config.js` and `postcss.config.js`), then `tools/scripts/aria-locales.js`, and writes a fresh `build/`.

`npm run dev` rebuilds on every change while you work. `tools/scripts/package.mjs` makes the release zip.

**Third-party libraries in the bundles**

All are open source, installed from npm at the versions in `package-lock.json` (after `npm ci`, each one's full source is in `node_modules/`). Their source is also published by their authors:

* React and React DOM — https://github.com/facebook/react
* React Aria Components (Adobe) — https://github.com/adobe/react-spectrum
* TanStack Query, Router, Table and Virtual — https://github.com/TanStack
* Tiptap (rich-text editor) and ProseMirror — https://github.com/ueberdosis/tiptap , https://github.com/ProseMirror
* highlight.js and lowlight (code highlighting) — https://github.com/highlightjs/highlight.js , https://github.com/wooorm/lowlight
* React Hook Form and its resolvers — https://github.com/react-hook-form/react-hook-form
* Zod — https://github.com/colinhacks/zod
* Zustand — https://github.com/pmndrs/zustand
* date-fns and @date-fns/tz — https://github.com/date-fns/date-fns
* DOMPurify — https://github.com/cure53/DOMPurify
* Lucide icons — https://github.com/lucide-icons/lucide
* qrcode-generator (QR codes for two-step verification) — https://github.com/kazuhikoarase/qrcode-generator
* SimpleWebAuthn browser (passkeys) — https://simplewebauthn.dev/ (npm package `@simplewebauthn/browser`)
* Inter font (Fontsource) — https://github.com/fontsource/font-files
* WordPress packages (@wordpress/*), loaded from WordPress itself where it provides them — https://github.com/WordPress/gutenberg

The PHP libraries ship as readable source, installed with Composer (`composer.json`): Action Scheduler in `vendor/` (https://github.com/woocommerce/action-scheduler), and WebAuthn in `vendor-prefixed/` (https://github.com/lbuchs/WebAuthn), renamed into the plugin's own namespace with Strauss so it cannot clash with another plugin's copy.

== Screenshots ==

1. Home: your to-dos and reminders for today, across every client and lead.
2. A client: details, health, the team on it and notes, with contacts, activity and files a tab away.
3. Leads: where each one stands, where it came from and its score.
4. A client's files, in folders, with previews.
5. Contacts: the people at each client.
6. Dark mode, here on the Clients list.

== Changelog ==

= 0.1.5 =
* Security: Word, Excel, PowerPoint, OpenDocument and similar ZIP-based documents are now uploaded in one piece and checked completely in memory — every file inside decompressed and read — before any of it is written to disk. A document holding code, macros or an archive is refused without being written, even temporarily. These documents can be up to 25 MB (less if the server allows less).
* Security: every chunk of every other upload is also checked for hidden ZIP entries naming code or archives, and is read together with the end of the chunk before it, so nothing can hide across a chunk boundary. Chunks must arrive in order.
* Other files, including large videos, still upload in resumable chunks as before.

= 0.1.4 =
* Security: sign-in links by email ("magic links") are removed. People sign in with their password (checked by WordPress's own `wp_authenticate()`), then two-step verification when it is on, or with a passkey.
* Security: accepting an invitation no longer signs anybody in. It turns the membership on and sends the person to the sign-in page with their address filled in.
* Security: every sign-in, passkeys included, now runs through WordPress's own `authenticate` filter before the session starts, so security plugins can refuse a blocked account or address.
* Security: an API key made in Cliezoo works only with the Cliezoo REST API. It is refused on every other REST route (WordPress users, plugins, themes, settings…) and cannot sign in to XML-RPC.
* Security: archives (zip, rar, 7z, tar, gz…) can no longer be uploaded, and code is never written: a file's type is checked before the upload starts, every chunk before it is stored, and the whole file before it is kept. ZIP-based documents (docx, xlsx, pptx, OpenDocument…) are opened and refused if they hold code, macros or archives. Archives uploaded by older versions can still be downloaded, but not copied or added to folder downloads.
* Private files for new sites are kept in `uploads/cliezoo` (the plugin's own name). Sites that already have `uploads/cliezoo-private` keep it. The `CLIEZOO_PRIVATE_DIR` setting, which could point outside the site, is removed.
* The private folder no longer holds a PHP `index.php`; it has an empty `index.html`.
* The React Aria language files in `build/aria-locales/` are now formatted and readable instead of minified, and the readme links the public source repository.

= 0.1.3 =
* The plugin now carries the complete source code of its compiled files, with `package.json`, `package-lock.json`, the webpack configuration and the build tools, so it can be read and rebuilt without downloading anything else.
* The readme's "External services" section says more plainly what is sent, when, and whose terms apply.
* The mail server setting no longer names any provider as an example.

= 0.1.2 =
* Every compiled file now names where its source is.
* Query counts for Cliezoo's developers are written to the debug log only when `CLIEZOO_QUERY_BUDGET` is set, never by default.

= 0.1.1 =
* Security: account, team, permission and settings changes can only be made in the app, never through an API key or the Abilities API.
* Accepting an invitation no longer changes the password of an account that already existed.
* Fixed: files handed to nginx (X-Accel-Redirect) now use a configured internal location, so subdirectory installs and moved folders work.
* Action Scheduler updated to 4.2.0.
* The readme documents the external services and the source code of every compiled file.

= 0.1.0 =
* First release.

== Upgrade Notice ==

= 0.1.5 =
Security: ZIP-based documents (docx, xlsx, pptx…) are checked completely before anything is written. Recommended for everyone.

= 0.1.4 =
Security: no more email sign-in links, invitations no longer sign in, API keys reach only the Cliezoo API, and archives and code are never uploaded. Recommended for everyone.

= 0.1.3 =
The plugin now includes the source code of its compiled files. No change to how it works.

= 0.1.2 =
Documentation of the source code. No change to how the plugin works.

= 0.1.1 =
Security and compatibility fixes. Recommended for everyone.

= 0.1.0 =
First release.
