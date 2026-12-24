---
paths:
  - 'app/Http/Controllers/Reports/**'
---

# Reports

## Build standard reports on StandardReportController
A queued report with one form extends App\Http\Controllers\Reports\StandardReportController and declares only $report, $request, $view, formValues() and, when needed, arguments(). Its tool key and required credentials come from the controller's entry in config/reports.php, so register it there; do not hard-code the key or re-check credentials. A CSV export uses App\Http\Controllers\Concerns\ExportsReportCsv (csvHeaders/csvRow; csvRows, csvFilenamePrefix and exportsOperationalFields only when they differ). Keep a custom controller on ReportController::runQueued only for a genuinely different flow (e.g. RunAudit, SalesReconciliation, ShipmentActivity).
