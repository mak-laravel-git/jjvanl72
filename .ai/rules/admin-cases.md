---
paths:
  - app/Http/Controllers/Backend/Admin/AllCasesController.php
  - app/Services/AdminCaseService.php
  - app/Services/DentalCaseFileZipService.php
  - resources/js/pages/backend/Admin/AllCases.tsx
  - resources/js/components/admin-case-detail-modal.tsx
---

# Admin All Cases

Admin All Cases is DB-backed via `AdminCaseService` + `DataTableService` (not mock data). Supports `search`, `filters[status]`, `filters[client_id]`, `filters[service]`, sort, and `per_page`. Frontend uses Wayfinder `admin/cases` index with debounced `router.get` like DentalClients. **Load** opens the shared create-case editor for that same case (`GET/PUT admin/cases/{dentalCase}/edit|update`, `adminMode: true`, AdminLayout); works for any status. Rows and modal use `database_id`. Case file zip download is `GET admin/cases/{case}/files/download` (`cases.view`); modal Download Files uses `@/routes/admin/cases/files` `download.url(caseNumber)`. Shared zip builder: `DentalCaseFileZipService`.

Prescription PDF: the modal's **Prescription PDF** button (shown when the case has items, `has_prescription_items`) first requests `GET admin/cases/{case}/prescription` (the stored `prescription` file, 404 if none or missing on disk). On 404 it loads `GET admin/cases/{case}/prescription/draft` (draft + catalog JSON) and builds the PDF in the browser with `buildPrescriptionPdfBlob`. The PDF hides prices and the total (`SHOW_PRICES = false` in `buildPrescriptionPdf.ts`). Its header prints the case client's real name, address and office number (`clientAddress` / `clientOfficeNumber` from `DentalCasePresenter::toDraft`; CreateCase resolves them from the selected client) — no placeholder lab details. PDFs stored before this change may still show prices until the case is re-saved. The zip puts uploads in `case-files/` and the stored prescription in `prescription/`.

## Case-created admin email and file viewer
When a case goes **Draft → Submitted** (`DentalCaseService::applyIntent`, portal or admin editor), `CaseSubmissionNotifier` writes one `case_email_outboxes` row per address in `CASE_NOTIFICATION_EMAIL` (comma-separated; unique per case+type+recipient, so re-saving or re-submitting never re-sends) and dispatches `SendCaseSubmittedEmailJob` on the `emails` queue `afterCommit`. The job locks the row, skips `sent`, sends `CaseSubmittedMail` over SMTP and records `sent`/`failed` + `last_error`. `cases:dispatch-pending-emails` (scheduled every minute) re-dispatches pending/stuck-sending/failed rows until `CaseEmailOutbox::MAX_ATTEMPTS`. An empty address list only logs a warning — submitting must never fail because of email. The mail attaches the Prescription first, then files by id, until the raw total passes `mail.case_notifications.attachment_max_bytes` (15 MB default); the rest are link-only. The patient name is intentionally not in the email. Use `format_file_size()` (helpers.php), not `Number::fileSize()` (needs `intl`). Production needs `APP_URL` set to the public URL (links) and `REDIS_QUEUE_RETRY_AFTER` above the 300s worker timeout.

Email links open `GET admin/cases/{case}/files/{file}` (`admin.cases.files.show`, Inertia `backend/Admin/CaseFileViewer`, login + `cases.view`; guests go to login and `LoginResponse` returns them to the link). Images/PDFs render inline; other types show a download prompt. Bytes come from `.../raw` (`admin.cases.files.raw`): inline only for jpeg/png/gif/webp/pdf, everything else (and `?download=1`) is an attachment, always `nosniff`. Files are resolved through the case's own `files()`, so a file id from another case is a 404.
