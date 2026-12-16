# YikaiCMS v2.4.0

> **A lightweight PHP CMS for business and export websites** · Source available, free for commercial use

[简体中文](./README.md) · **English** · [日本語](./README.ja.md)

[![Release](https://img.shields.io/github/v/release/bluesailor/yikaicms?label=release)](https://github.com/bluesailor/yikaicms/releases/latest)
[![CI](https://github.com/bluesailor/yikaicms/actions/workflows/ci.yml/badge.svg)](https://github.com/bluesailor/yikaicms/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4.svg?logo=php)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-source%20available%20·%20free%20commercial%20use-green.svg)](./LICENSE)

**[Live demo](https://demo.yikaicms.com)** · **[Download the latest release](https://github.com/bluesailor/yikaicms/releases/latest)** · **[Tutorial](https://www.yikaicms.com/tutorial.php)** (Chinese) · [Website](https://www.yikaicms.com) · [Changelog](https://www.yikaicms.com/changelog.html)

<p align="center">
  <img src=".github/readme/frontend.webp" alt="YikaiCMS front-end home page (Default theme)" width="49%">
  <img src=".github/readme/builder.webp" alt="Yikay Builder editing the home page visually" width="49%">
</p>
<p align="center"><sub>Left: front-end home page (Default theme) · Right: editing the home page in Yikay Builder</sub></p>

YikaiCMS is a lightweight, multilingual, visual website system for companies. It deploys on plain PHP with MySQL or SQLite, and ships the columns, products, news, case studies, inquiry forms and SEO a company website needs, without a pile of plugins. Sites can be built in 18 languages (Simplified and Traditional Chinese, English, Japanese, Korean, Spanish, French, German, Russian, Arabic and more, with right-to-left layout for Arabic and Persian). The admin is available in 18 languages: Simplified Chinese, English and Japanese ship with the package, and the others download on demand as signed language packs.

---

## Who it is for

- Company websites, manufacturer websites and multilingual export websites
- Agencies and freelancers who build websites for clients
- Site owners and PHP developers who use aaPanel (BT Panel) or shared hosting and want plain PHP deployment

A site with a dozen or so columns, a few hundred products and one or two thousand pieces of content works with YikaiCMS out of the box.
Large online shops and community forums are not what it is built for.

## Install in 3 minutes

1. Download the full package [yikaicms-v2.4.0.zip](https://github.com/bluesailor/yikaicms/releases/download/v2.4.0/yikaicms-v2.4.0.zip) (checksum: [yikaicms-v2.4.0.sha256](https://github.com/bluesailor/yikaicms/releases/download/v2.4.0/yikaicms-v2.4.0.sha256)), unzip it and upload it to your web root (a subdirectory also works).
2. Make sure the site root (the installer writes `installed.lock` there), `/config/`, `/uploads/` and `/storage/` are writable, open `http://your-domain/install/` in a browser and follow the wizard, choosing MySQL or SQLite.
3. Set up URL rewriting (aaPanel: Website → Settings → URL rewrite, add the line `include /www/wwwroot/<your-site-directory>/deploy/nginx-baota.conf;`).
4. Sign in to the admin and pick one of 40+ industry whole-site templates (Chinese, Japanese and English) in **Site setup**, or start by editing the demo content.

Rewrite rules for each kind of host, security rules and fixes for common 404s are in [Installation and deployment](#installation-and-deployment) below.

> **Try it on Windows**: in [Yikai Panel](https://github.com/bluesailor/yikai-panel), create a project and choose "YikaiCMS latest". It downloads the release, creates the database and installs it for you, with no server setup.

## Key features

- **Whole-site templates** — Pick from 40+ industry templates in the admin (machinery, guesthouses, bakeries, solar, logistics, Japanese and English export sites and more) and import them together with the plugins they need. If you don't like the result, restore the snapshot taken before the import. You can also export your own finished site as a template package (Pro).
- **Company content** — Unlimited nested columns; articles, products (multi-level categories, specifications, image galleries), case studies, downloads, jobs, albums, single pages and company history
- **Yikay Builder** — Visual drag-and-drop editing for pages, the home page, headers and footers, detail pages, list pages, the search page and the 404 page, with separate desktop, tablet and mobile previews and settings
- **Light shop** — Free shop plugin (installed on demand from the plugin market since 2.0.4): product variants and stock, cart, WeChat Pay and Alipay, shipping zones and fees, orders and refunds
- **Multilingual and export** — Multilingual sites in 18 languages (including Traditional Chinese and right-to-left Arabic and Persian). Edit content and home page sections per language; common column names are translated automatically from a built-in dictionary. Admin interface in 18 languages (3 bundled, 15 downloaded on demand as signed language packs). Language URLs can use a prefix (`/en/`) or a separate language domain (`en.example.com`), with hreflang and multilingual SEO.
- **Forms and inquiries** — Visual form designer, product inquiries, email notifications, spam protection
- **SEO** — Sitemap, Open Graph tags, canonical URLs, webmaster verification, custom URLs
- **AI content assistant** — Generates titles, summaries, body text and SEO fields. Translates whole articles, products (including specifications), single pages and builder pages into drafts that you check in a private preview before publishing. Save several API configurations and choose one as the primary API. Works with OpenAI, Claude, DeepSeek, Qwen, Zhipu GLM, SiliconFlow, Kimi, Xiaomi MiMo, Tencent Hunyuan and any OpenAI- or Anthropic-compatible API.
- **Themes and plugins** — Ships with the Default theme (more themes install on demand from the theme market), plugin hooks, and in-admin theme, whole-site template and plugin markets (signature-verified)
- **Migrating from WordPress** — A command-line import for posts, pages, WooCommerce products, categories and tags, Yoast SEO, WPML languages, Contact Form 7 forms, navigation menus and ACF fields. Every piece of content can have a custom URL, old URLs redirect with 301 automatically, and a redirect manager handles bulk imports and whole-directory redirects.
- **Accessibility** — Automated WCAG 2.2 AA checks on the front end and in the admin: form labels, button names, color contrast, target sizes and page landmarks. The site health check can scan the current theme and published content.
- **Operations** — Roles and permissions, backup and restore, online upgrades (full or incremental packages), site health and content checks, and support for running in a subdirectory. When you need help, you can give official support time-limited access (started by the site owner and revocable at any time); once authorized, the site can also receive signed remote upgrades and repairs.

<details>
<summary><b>Feature details</b></summary>

### Content management
- **Columns** — Unlimited column tree with drag-and-drop ordering and several column types (list, single page, products, cases, downloads, jobs, albums, external link)
- **Products** — Multi-level categories, brands, tags, image galleries, specifications and prices; custom URLs for products and product categories. Bulk import from a spreadsheet plus images packed into an import package, with checks for missing, wrong and duplicate images before import and undo for a whole batch. Export by category from a local copy and import online so only changed products are synced.
- **Articles** — Multiple categories, pinned / featured / popular flags, HugeRTE rich-text editing
- **Cases, jobs and downloads** — Industry solutions and success stories; job postings with filters; file categories, local uploads and external links, download counts
- **Single pages and company history** — Static pages such as the company profile and service process; timelines in several layouts, embeddable on any page with the `[timeline]` shortcode
- **Custom content types** — Define content types in the admin (team, solutions, FAQ…) and get create / edit / delete screens plus front-end list and detail pages automatically

### Whole-site templates
- **Template market** — Browse 40+ official templates (Chinese, Japanese and English) in **Site setup** or the **Whole-site template market**, with a live demo for each; the plugins a template uses are installed and enabled during import
- **Safe import** — Large packages are processed in batches, a check report follows the import, and you can restore the snapshot taken before the import. Sites that already have content must confirm a backup before importing.
- **Export (Pro)** — Package a whole site (theme, columns, content, products, forms, media and plugin data) as a template to reuse for other client sites; it imports on any version in the same release line (for example 2.0.x)

### Yikay Builder
- **Visual editing** — Section → column → element structure with drag-and-drop ordering and ready-made elements (heading, rich text, image, button, video, card, carousel, image slider, navigation, form, pricing plan, testimonials and more)
- **Live preview** — Desktop, tablet, mobile and wide-screen breakpoints, responsive spacing and visibility controls
- **Templates, sections and components** — Built-in full-page templates, header and footer presets and common sections, inserted in one click. Components (Pro) are built once and used in many places: edit the master and every instance updates. They can be nested, pinned to a version, given variants and carried in template packages, and 8 preset components are included (feature card, pricing card, team member, FAQ and more).
- **Layout and dynamic content** — Add a layout from one entry point (equal or proportional columns); split columns and containers into more columns in place, again and again; drag on the canvas to adjust spacing, height and single-column width; nested containers, CSS Grid; container query loops and `{{source.field}}` dynamic tags
- **Styles and code** — Elements, sections and section titles can have an ID, CSS classes, attributes and custom CSS, plus page-level CSS; image framing, grouped lightboxes and element animations
- **Site page templates** — Design your own detail pages for products, articles and custom content, plus column list pages, the search page and the 404 page, and assign them by category or column
- **Pro features** — Loop templates, display conditions, style presets, tables, pricing plans, global classes and element interactions come with the Yikay Builder Pro plugin (Pro license required, installed from the plugin market). Content maintenance mode, single-page frame overrides and whole-site template export only need a registration code. Published content always keeps displaying.

### Home page and themes
- **Home page sections** — Slider, about us, statistics, key strengths, column content, testimonials, partners and call to action; editable per language, with drag-and-drop ordering and individual on/off switches
- **Themes** — Ships with Default (standard); Business (dark corporate), Minimal and more install on demand from **Appearance & Extensions → Theme → Marketplace**
- **Template overrides** — Three template layers (layouts / blocks / partials) with theme.json validation

### Media and interaction
- **Media library and albums** — Images and files managed in one place with automatic thumbnails; multiple albums with drag-and-drop ordering
- **Slider** — Separate desktop and mobile images, scheduled display, grouped management
- **Testimonials** — Customer name, title and company, quote, avatar and rating per language, with drag-and-drop ordering; testimonial sliders read them directly
- **Forms and inquiries** — Visual form designer, embedded with the `[form-slug]` shortcode; inline inquiries on product detail pages, multi-stage status tracking, email templates
- **Members and social** — Front-end registration and sign-in, sign-in required for downloads; icons for common social platforms and live chat; friendly links

### AI content assistant
- Works with OpenAI, Claude (Anthropic), DeepSeek, Qwen, Zhipu (GLM), SiliconFlow, Kimi, Xiaomi MiMo, Tencent Hunyuan (TokenHub) and any OpenAI- or Anthropic-compatible API
- Several API configurations: save multiple endpoints, keys and models, pick one as the primary API and switch at any time; translation can use its own model
- Generates the title, summary, tags, URL slug and body in one go; rewrite and polish, continue writing, SEO optimization, summaries
- Writes image alt text from the image (needs a model that can read images); the media library can fill in all missing alt text in one click
- Content translation: titles, summaries, body text and SEO fields of articles, products, columns, single pages, cases, product categories, jobs and downloads are translated together. Product specifications keep model numbers, values and units, and builder pages translate only visible text. Missed translations and terminology are checked and compared with the original. Translations are saved as drafts and can be redone with **Retranslate with AI**.
- Private draft preview: unpublished content previews with the front-end design, visible only to signed-in admins and never indexed by search engines
- API keys are stored encrypted; call logs and token usage statistics

### System administration
- **Roles and permissions** — Multiple roles with edit / delete permissions per content type; the **Maintenance** permission can be granted on its own (upgrades, health checks, database backups, without access to business data)
- **Database** — One-click backup, export by table, SQL import, log cleanup
- **Upgrades** — Built-in update check, online upgrades with full or incremental packages and an automatic backup first; optional automatic upgrades (security updates only, or every stable release, within a maintenance window) and upgrade email notifications
- **SEO and security** — Sitemap / Open Graph / canonical / webmaster verification; login protection, IP allowlist, form flood protection
- **Custom fields** — Add custom fields to products, articles and other content: text, rich text, number, date, switch, single / multiple choice, image / gallery, file, link and color. Field groups, repeaters, related content, and fields on columns, product categories and the site-wide options page need a Pro license. Yikay Builder reads them with dynamic tags such as `{{product.meta.field}}`, and ACF fields can be imported from WordPress.

### Plugins

**Bundled**: back-to-top button and a cookie consent banner (GDPR / PIPL, Google Consent Mode v2). Product import has been part of the core since 2.3.0 (**Products & Display → Import products** in the admin) and is no longer a plugin.

**Plugin market** (**Appearance & Extensions → Plugins → Plugin market** in the admin, verified with SHA256 and RSA signatures): light shop, Traditional Chinese language pack (needed when Traditional Chinese is enabled), site announcements, admin menu ordering, database search and replace, analytics integration, SEO assistant, logo maker, product carousel, easy login, companion plugins for whole-site templates (such as guesthouse booking inquiries), and Yikay Builder Pro, which needs a Pro license.

</details>

---

## Installation and deployment

### Requirements

| Item | Requirement |
|------|-------------|
| PHP | >= 8.2 (8.3+ recommended); the full unit test suite runs on 8.2 / 8.3 / 8.4 / 8.5 for every commit |
| Database | MySQL 5.7 / 8.0 / 8.4 LTS (utf8mb4) or SQLite 3 |
| Web server | Apache (with `mod_rewrite`) or Nginx |
| PHP extensions (required) | pdo, json, mbstring, fileinfo, dom |
| PHP extensions (recommended) | curl, openssl, gd, zip, simplexml (for online upgrades, thumbnails, license checks and XLSX import) |

> These requirements are defined in one place, `includes/RuntimeRequirements.php`, which the installer, the site health check and the compatibility layer all read.
> Change them only there. `simplexml` is only used when product import reads XLSX spreadsheets; you can skip it if you don't import XLSX.

### Try it locally: Yikai Panel

[Yikai Panel](https://github.com/bluesailor/yikai-panel) is Yikai's local PHP development environment for Windows: Nginx / Apache, PHP 8.0 / 8.2 / 8.5, MySQL 5.7 / 8.0 and SQLite in one install, driven from a graphical interface, with no command line, Docker or WSL.

- Create a project and choose "YikaiCMS latest": the panel downloads the latest release, creates the directory and database, and finishes the installation, so you can open the admin right away.
- Each project has its own domain, PHP version, database, HTTPS and rewrite rules; existing PHPStudy sites can be moved in with one click.
- Good for trying it locally, building templates and demonstrating to clients; for a live site, deploy to a server as described below.

Download: [panel.yikai.cn](https://panel.yikai.cn) (Windows 10 / 11 x64, Chinese / English / Japanese interface).

### 1. Download and deploy

- Full package: [yikaicms-v2.4.0.zip](https://github.com/bluesailor/yikaicms/releases/download/v2.4.0/yikaicms-v2.4.0.zip); release notes in the [v2.4.0 release](https://github.com/bluesailor/yikaicms/releases/tag/v2.4.0). Each release comes with a `.sha256` checksum file; older versions are under [Releases](https://github.com/bluesailor/yikaicms/releases).
- Installed sites can upgrade online from **Maintenance → System upgrade** in the admin, with no manual download.
- Developers can also clone the repository: `git clone https://github.com/bluesailor/yikaicms.git`

Make sure these are writable: the site root (the installer writes `installed.lock` there), `/config/`, `/uploads/` and `/storage/`.

### 2. Run the installer

Open `http://your-domain/install/` in a browser and follow the wizard.

Both MySQL and SQLite are supported.

### 3. Set up URL rewriting

**"The home page works but every column gives a 404" almost always means this step was skipped.**

YikaiCMS has a built-in PHP router (`includes/Dispatcher.php`). All the server has to do is hand every request for a file that doesn't exist to `index.php`; PHP handles the rest of the routing.
So most hosts need one catch-all rule, not a rewrite rule per route.

#### Apache

`.htaccess` is included. Make sure `mod_rewrite` is enabled and `AllowOverride All` is set.

#### aaPanel / BT Panel (Nginx)

Website → **Settings** → **URL rewrite**, add this line and save (no restart needed):

```nginx
include /www/wwwroot/<your-site-directory>/deploy/nginx-baota.conf;
```

Besides the routing rules, the bundled `deploy/nginx-baota.conf` blocks sensitive directories such as `config/`, `storage/` and `install/sql/`, and refuses to run PHP inside `uploads/`. Unzipping a new package during an upgrade updates this file too, and reloading the configuration in the panel applies it. If you'd rather not use `include`, you can paste the whole file into the rewrite box instead, but then you have to paste it again after every upgrade.

> ⚠ **Don't just pick the wordpress preset.** It contains only a catch-all:
>
> ```nginx
> location / {
>     try_files $uri $uri/ /index.php?$query_string;
> }
> ```
>
> `try_files` serves **any file that exists on disk** first, and a SQLite site keeps its database inside the site directory at `storage/database.sqlite`. Without an extra deny rule, the database is downloadable as a static file and never goes through the application's access checks; the bundled `.htaccess` only works on Apache, and Nginx ignores it.
> After deploying, check right away: opening `/storage/database.sqlite` in a browser must return 403 or 404.

#### Alibaba Cloud / HiChina shared hosting

In the host control panel → **Advanced environment settings** → **NGINX settings**, **replace** the default `location / {}` and `location ~ /\.ht {deny all;}` blocks entirely with the following, then save (it takes effect without a restart):

```nginx
location ~ ^/(config|storage|vendor|includes|bin|migrations|recipes)/ {
    deny all;
}
location ~ ^/uploads/.*\.(php|phtml|phar|php[0-9])$ {
    deny all;
}
location ~* \.(md|sql|bak|example|dist|conf|lock|yml|yaml)$ {
    deny all;
}
location ~ ^/deploy/ {
    deny all;
}
location = /mcp {
    rewrite ^ /mcp/index.php last;
}
location = /mcp/ {
    rewrite ^ /mcp/index.php last;
}

location = /install/ {
    rewrite ^ /install/index.php last;
}
location ~ ^/install/(?!index\.php$) {
    deny all;
}
location ~ /\.(git|env|htaccess|htpasswd) {
    deny all;
}
location ~ ^/(composer\.(json|lock)|package(-lock)?\.json)$ {
    deny all;
}
location / {
    if (!-e $request_filename) {
        rewrite ^ /index.php last;
    }
}
```

> This panel only allows `location` / `allow` / `deny` / `try_files` / `rewrite` / `return` / `if` / `set`, and the last seven must sit inside a `location`; the rules above follow those limits.
> They match `deploy/aliyun-nginx-minimal.txt` in the source rule for rule (that file explains each one): sensitive directories, PHP in the upload directory, documentation and SQL files, and everything in the install directory except its entry point are blocked at the server.

#### Your own Nginx

See `deploy/nginx-server.conf` in the source for a complete example, then run `nginx -s reload`.

#### Running in a subdirectory

The installer, front end, admin and visual editor all work in a subdirectory, and `.htaccess` works whether it sits in the domain root or the subdirectory.
For one Nginx server block serving several first-level subdirectory sites, see `deploy/nginx-subdirectories.conf` in the source and the notes in [`deploy/SUBDIRECTORY.md`](./deploy/SUBDIRECTORY.md).

#### Multilingual URLs and language domains

Language prefixes (`/en/`, `/ja/`) work with the rules above. For language domains such as `en.example.com`, or when a newly added language won't open on an upgraded older site, see [`deploy/LANGUAGES.md`](./deploy/LANGUAGES.md).

Other environments (Apache hosts that only allow minimal rules, Alibaba Cloud Apache shared hosting and more) are compared in [`deploy/README.md`](./deploy/README.md).

#### Still getting 404s?

Check in this order: is the column enabled → does its slug clash with another column or single page → is the column type "External link" (these only redirect and have no page of their own) → is **Static HTML** generation on (pages are then served from generated static files, so a new column needs one more generation run).

### 4. After installation

- Delete or rename the `/install/` directory
- Make sure `DEBUG` is `false`

---

## Developer documentation

The documents below are in Chinese.

- [AI development entry point](./deploy/AI-DEVELOPMENT.md)
- [Template authoring entry point](./deploy/TEMPLATE-AUTHORING.md) (read this first for themes, whole-site templates and Blox templates)
- [Plugin development guide](./deploy/PLUGIN-DEVELOPMENT.md)
- [Theme development guide](./deploy/THEME-DEVELOPMENT.md)
- [Whole-site template workflow](./deploy/SITE-TEMPLATE-WORKFLOW.md) · [Plugin data in whole-site templates](./deploy/SITE-TEMPLATE-PLUGIN-DATA.md)

They are written for developers and for AI coding assistants, and do not cover Yikay Builder plugin development. The index of all deployment and development documents is [`deploy/README.md`](./deploy/README.md).

### Directory structure

```
├── admin/          # Admin
├── assets/         # Static assets (CSS, JS, fonts)
├── config/         # Configuration
├── includes/       # Core code (models, functions, hooks, AI, builder engine)
├── install/        # Installer + SQL scripts (MySQL / SQLite)
├── lang/           # Language packs
├── plugins/        # Plugins
├── themes/         # Runtime themes (Default bundled, others from the theme market)
├── marketplace/    # Theme market sources (not part of the CMS release package)
├── uploads/        # User uploads
└── storage/        # Cache and logs
```

### Tech stack

| Layer | Technology |
|-------|------------|
| Back end | PHP 8.2+, plain PHP, no framework |
| Database | MySQL 5.7 / 8.0 / 8.4 LTS / SQLite 3, PDO |
| Front-end styles | Tailwind CSS v4 |
| Front-end interaction | Alpine.js v3 |
| Rich text | HugeRTE (MIT fork of TinyMCE 6) |
| Slider | Swiper |
| Drag-and-drop ordering | SortableJS |
| AI APIs | OpenAI / Anthropic / DeepSeek / Qwen / Zhipu |

---

## License

YikaiCMS is **source available and free for commercial use** under the [YikaiCMS Software License Agreement](LICENSE), Copyright (c) 2026 Yikai.
It is not an OSI open-source license such as MIT, GPL or Apache. The main terms:

- **Free for commercial use**: building sites for yourself or your company, building sites for clients, modifying the source, and developing and selling your own themes and plugins are all free.
- **No attribution required on the front end**: whether to show a copyright notice is up to you.
- With free use, the Powered by YikaiCMS mark, website link and version number in the **admin** must stay (a commercial license lets you hide them).
- **Redistributing the software itself, rebranding it or listing it in a software marketplace needs separate written permission**; delivering a website to a single client is not redistribution.

The Chinese text of [LICENSE](LICENSE) prevails (it includes an English summary for reference); this section is only a summary.

Bundled third-party components are licensed under their own terms; see [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).

## Links

- Website: [https://www.yikaicms.com](https://www.yikaicms.com)
- Demo: [https://demo.yikaicms.com](https://demo.yikaicms.com)
- Yikai Panel (local environment for Windows): [https://github.com/bluesailor/yikai-panel](https://github.com/bluesailor/yikai-panel)
- Tutorial: [https://www.yikaicms.com/tutorial.php](https://www.yikaicms.com/tutorial.php)
- Changelog: [https://www.yikaicms.com/changelog.html](https://www.yikaicms.com/changelog.html)
