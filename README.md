# Cliezoo

Run your client business inside WordPress: CRM, projects, tasks, files, a client portal, documents with e-signature, invoices and time.

This is the public source code of the Cliezoo WordPress plugin (slug `cliezoo`), as published on WordPress.org. Website: [cliezoo.com](https://cliezoo.com/) · Documentation: [cliezoo.com/docs](https://cliezoo.com/docs/).

Licensed under the GPL, version 2 or later (see `LICENSE`).

## What is where

| Folder / file | What it holds |
|---|---|
| `cliezoo.php` | The main plugin file |
| `src/` | PHP: modules, REST API, permissions, storage, mail, payments, AI |
| `lib/pdf/` | Cliezoo's own PDF library, in plain PHP, with its fonts |
| `templates/` | The HTML shells the app and public pages are drawn in |
| `blocks/` | The `block.json` of each block-editor block |
| `config/` | Data the plugin reads (such as which features are Pro's) |
| `app/` | TypeScript/React and CSS source of everything in `build/` |
| `app/shell/` | The app's frame, settings, account and sign-in screens |
| `app/modules/` | One folder per area: leads, clients, contacts, deals, projects, boards, files, documents, invoices, time, forms, docs, calendar, conversations, portal, reports and the rest |
| `app/packages/` | Shared code: `data` (API client, cache), `ui` (design system), `app` (router, lists, forms) |
| `app/public/` | Public pages: sharing links, signing, paying, forms |
| `app/blocks/`, `app/embed/` | The blocks' editor code, and the script that sizes an embedded form |
| `app/styles/` | CSS (Tailwind) |
| `tools/webpack/aria-english-only.js` | A webpack loader that keeps only English in React Aria's string modules |
| `tools/scripts/aria-locales.js` | Writes `build/aria-locales/*.js`, React Aria's interface strings for each other language, formatted and readable |
| `licenses/`, `languages/` | Font licences, and the translation template |

`build/`, `vendor/` and `vendor-prefixed/` are generated and are not in this repository.

## Building the JavaScript and CSS

You need Node.js 20 or newer and npm.

```bash
npm ci
npm run build
```

`npm run build` runs webpack through `@wordpress/scripts` (configured in `webpack.config.js` and `postcss.config.js`) and then `tools/scripts/aria-locales.js`, and writes `build/`. While you work, `npm run dev` rebuilds on every change.

Every compiled file starts with a comment naming this repository as its source. The bundles are minified, never obfuscated.

## PHP libraries

You need Composer and PHP 8.1 or newer.

```bash
composer install
composer prefix-vendor
```

This installs [Action Scheduler](https://github.com/woocommerce/action-scheduler) into `vendor/`, and [WebAuthn](https://github.com/lbuchs/WebAuthn) into `vendor-prefixed/`, renamed into the plugin's namespace with [Strauss](https://github.com/BrianHenryIE/strauss) so it cannot clash with another plugin's copy.

## Building the plugin zip

With `build/`, `vendor/` and `vendor-prefixed/` made as above, the plugin folder is ready to copy into `wp-content/plugins/cliezoo/`. The release zip on WordPress.org also carries this source: `app/`, `tools/`, `package.json`, `composer.json`, `composer.lock` and the build configuration, so the plugin can be read and rebuilt from its own folder. It leaves out only the tests.

## External services

Cliezoo needs no account or service of its own and contacts nothing by itself (Revoye, an optional AI service by Degird, is used only when an administrator adds a Revoye key). Every service it can contact, what is sent, when and why, with each service's terms and privacy policy, is listed in [readme.txt](readme.txt), under "External services". Each one is off until an administrator sets it up, or until a person uses it.

## Reporting a bug or a security problem

Bugs, ideas and pull requests are welcome here. Please report security problems privately to hello@degird.com, not in a public issue (see `SECURITY.md`).
