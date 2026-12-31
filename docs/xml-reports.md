# XML custom reports

Use `SageXmlReportClient` with PHP DOM, an authenticated REST client and the
company's authorized Web Services sender credentials. Keep the sender password
in server-side configuration. The XML client uses a separate HTTP transport
and exchanges the REST token for a session via `GET /services/core/session/id`.
It validates that session with an isolated `getAPISession` request and uses
the returned Intacct gateway. Never log request bodies or session responses.

```php
use Dprmc\SageIntacctRestApi\Services\SageXmlReportClient;

$reports = new SageXmlReportClient($client, $senderId, $senderPassword);
$definition = $reports->readReport($reportName, interactive: true);
foreach ($definition->columns as $column) {
    // The same label may have several distinct full paths.
    $fields[$column['fullPath']] = $column['label'];
}
```

The default method returns the definition of an original report. Use
`interactive: true` for the Interactive Custom Report Writer. Original reports
may return prompts and sort fields without explicit columns. Inspect
`$definition->dataXml` for the result data element. Escape this string in HTML.

## Running a report

Set `returnDef: false` to start a job. For original reports, use tabular reports
without grouping. Supply the argument names from the report definition.
The example below uses a report with a date range prompt.

```php
$job = $reports->readReport(
    report: $reportName,
    returnDef: false,
    arguments: ['APBILL.TEST_DATE' => ['FROM_DATE' => '01/01/2026', 'TO_DATE' => '01/31/2026']],
    pageSize: 20,
);

// Keep the report ID for subsequent calls. Poll after a delay if pending.
$page = $reports->readMore($job->reportId);
```

If `$page->status` is `PENDING`, wait before retrying. Process each ready
page's `dataXml` and repeat `readMore` with the original ID while
`$page->remaining > 0`. The client does not automatically retry XML submissions.

See [Sage custom reports](https://developer.intacct.com/api/customization-services/custom-reports/)
and [Sage API sessions](https://developer.intacct.com/api/company-console/api-sessions/).
