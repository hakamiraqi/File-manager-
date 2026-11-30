# Masmari

**Self-hosted document archive, file sharing and digital library, with OCR search and an AI reading assistant.**

Masmari is a complete Laravel application for organisations that keep a lot of paper and digital documents: universities, schools, libraries, clinics, law firms and government offices. Users upload scans, PDFs, Office files and videos; Masmari reads the text inside them (including scanned pages, through OCR), files them into an archive by rules you define, and lets people find any document by a word written inside it.

Built from scratch on **Laravel 13, Inertia.js, Vue 3 and MySQL**. English and Arabic ship out of the box, with automatic right-to-left layout and an in-app translation editor for any other language.

> Arabic documentation for developers: [docs/README.ar.md](docs/README.ar.md)

---

## What sets it apart

- **OCR for scanned documents.** Scanned PDFs and images become searchable, in any language Tesseract supports (100+). A load monitor keeps OCR from slowing the server down.
- **Search inside documents.** Text from Word, PDF, PowerPoint, spreadsheets and scans is indexed, so search finds what a file *says*, not only its name.
- **Rule-based archive.** Define keywords (for example "invoice", "incoming letter", "contract") and Masmari sorts matching documents into archive categories automatically, then re-sorts old files when you change the rules.
- **AI reading assistant.** Ask questions about the document you are reading and get a summary or an answer. The admin enters their own AI API key in settings.
- **Digital library module.** Books, copies, members, loans, holds, fines, a shelf map of the reading room, RFID tagging, MARC import and two-way sync with the Koha library system. Optional: switch it off if you only need the archive.
- **Theses repository.** Thesis records with similarity check, CSV import/export and an OAI-PMH endpoint for harvesters.
- **PDF toolbox.** Merge, split, organise, rotate, compress, protect, unlock, watermark, page numbers, PDF to images, images to PDF, Office to PDF, PDF to Word and to text, plus sign and fill in the built-in reader.
- **Interactive video lectures.** Streaming with seeking, subtitles, several qualities, in-video questions with grades, comments and playlists.
- **Offline server edition.** A Windows package runs the whole system on a local network without internet.
- **Mobile app.** A Flutter client over the documented REST API.

## File management and sharing

- Personal and shared folders with unlimited nesting; upload, download, copy, move, rename, bulk actions.
- Chunked uploads for very large files, whole-folder upload, remote URL upload with SSRF protection, ZIP upload with optional extraction.
- Thumbnails for images, video and the first page of PDFs.
- Share links with password, expiry, download limit, one-time use, short links and email delivery.
- Guest browsing of folders the admin marks public.
- Trash with restore and scheduled clean-up; ZIP download of many items.
- Folder themes: colours, logo and cover per folder.

## Administration and security

- Four customisable roles with a per-action permission matrix, and sub-admins with limited powers.
- Users, storage quotas, self-registration on/off.
- Sign-in with email, Google, GitHub or LinkedIn; two-factor authentication.
- Captcha or Google reCAPTCHA, IP allow/block lists, allowed/blocked file extensions.
- SMTP settings and per-event email notifications from the admin panel.
- Activity log and analytics charts.
- Twelve colour skins or custom CSS, logo and header image.
- Translation editor for every interface string.
- Database backups.

## Requirements

| Software | Version |
|---|---|
| PHP | 8.4 or newer, with `pdo_mysql`, `mbstring`, `zip`, `gd` or `imagick`, `fileinfo`, `bcmath` |
| MySQL / MariaDB | MySQL 8.0+ or MariaDB 10.6+ |
| Composer | 2.x |
| Node.js | 18+ (only to rebuild the front end) |
| Web server | Nginx or Apache |

Optional tools unlock extra features: **Tesseract** (OCR), **LibreOffice** (Office conversion and previews), **FFmpeg** (video thumbnails and qualities), **Poppler / qpdf / Ghostscript** (PDF tools).

## Install in the browser

1. Upload the files to your server and point the web root at the `public/` folder.
2. Create an empty MySQL or MariaDB database.
3. Open your site. The installer starts by itself: it checks the server, asks for the database details, creates the tables and your administrator account.

No terminal is needed. The installer disappears once it has finished.

## Install from the command line

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
# set APP_URL, APP_LOCALE (en or ar) and the DB_* values in .env
php artisan migrate --seed
php artisan storage:link
```

The seeder creates a demo admin (`admin@filenest.test` / `password`); change it straight away. The compiled front end ships in `public/build`; run `npm ci && npm run build` only if you change it.

Then add the scheduler to cron:

```
* * * * * cd /path/to/masmari && php artisan schedule:run >> /dev/null 2>&1
```

Full step-by-step instructions, an Nginx example and the REST API reference are in the developer documentation.

## License

Commercial software. See the license that came with your purchase.
