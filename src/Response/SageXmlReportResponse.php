<?php

declare(strict_types=1);

namespace Dprmc\SageIntacctRestApi\Response;

use DOMElement;
use DOMXPath;

final class SageXmlReportResponse
{
    /** @var list<array{label: string, path: string, fullPath: string}> */
    public readonly array $columns;
    public readonly string $dataXml;
    public readonly string $object;
    public readonly string $status;
    public readonly string $reportId;
    public readonly int $remaining;

    public function __construct(DOMElement $data)
    {
        // Keep only function data. Never retain the response control or authentication blocks.
        $this->dataXml = $data->ownerDocument->saveXML($data);
        $xpath = new DOMXPath($data->ownerDocument);
        $this->object = $xpath->evaluate('string(report_definition/OBJECT)', $data);
        $this->status = $xpath->evaluate('string(report_results/STATUS)', $data);
        $this->reportId = $xpath->evaluate('string(report_results/REPORTID)', $data);
        $this->remaining = (int)$data->getAttribute('numremaining');
        $columns = [];
        foreach ($xpath->query('report_definition/COLUMNS/COLUMN', $data) as $column) {
            $columns[] = [
                'label' => $xpath->evaluate('string(LABEL)', $column),
                'path' => $xpath->evaluate('string(PATH)', $column),
                'fullPath' => $xpath->evaluate('string(FULLPATH)', $column),
            ];
        }
        $this->columns = $columns;
    }
}
