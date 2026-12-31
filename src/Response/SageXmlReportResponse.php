<?php

declare(strict_types=1);

namespace Dprmc\SageIntacctRestApi\Response;

use DOMElement;
use DOMXPath;

final class SageXmlReportResponse
{
    /** @var list<array{label: string, path: string, fullPath: string}> */
    public readonly array $columns;
    /** @var list<array<string, string>> Result tags as returned, including empty fields. */
    public readonly array $rows;
    public readonly int $totalCount;
    public readonly string $dataXml;
    public readonly string $object;
    public readonly string $status;
    public readonly string $reportId;
    public readonly int $remaining;

    public function hasMore(): bool
    {
        return $this->status === 'PENDING' || $this->remaining > 0;
    }

    public function __construct(DOMElement $data, string $requestedReportId = '')
    {
        // Keep only function data. Never retain the response control or authentication blocks.
        $this->dataXml = $data->ownerDocument->saveXML($data);
        $xpath = new DOMXPath($data->ownerDocument);
        $this->object = $xpath->evaluate('string(report_definition/OBJECT)', $data);
        $id = trim($xpath->evaluate('string(report_results/REPORTID)', $data));
        $this->reportId = $id !== '' ? $id : $requestedReportId;
        $this->remaining = (int)$data->getAttribute('numremaining');
        $this->totalCount = (int)$data->getAttribute('totalcount');

        // A pending readMore can put STATUS inside a single data node. Once ready,
        // each data node is a row and STATUS is its sibling, even when more pages remain.
        $status = trim($xpath->evaluate('string(report_results/STATUS | report/STATUS)', $data));
        $nodes = $xpath->query('report/data', $data);
        if ($status === '' && $nodes->length === 1 && (int)$data->getAttribute('count') === 0
            && $xpath->evaluate('count(report/data/*)', $data) === 1.0) {
            $status = trim($xpath->evaluate('string(report/data/STATUS)', $data));
        }
        $this->status = $status;
        $rows = [];
        if ($status !== 'PENDING' && $data->getAttribute('count') !== '0') {
            foreach ($nodes as $node) {
                $row = [];
                foreach ($node->childNodes as $field) {
                    if ($field instanceof DOMElement) {
                        $row[$field->tagName] = $field->textContent;
                    }
                }
                $rows[] = $row;
            }
        }
        $this->rows = $rows;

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
