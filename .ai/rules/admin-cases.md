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
