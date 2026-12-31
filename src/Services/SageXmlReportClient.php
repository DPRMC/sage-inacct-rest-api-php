<?php

declare(strict_types=1);

namespace Dprmc\SageIntacctRestApi\Services;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Dprmc\SageIntacctRestApi\Exception\SageIntacctRequestException;
use Dprmc\SageIntacctRestApi\Http\SageIntacctClient;
use Dprmc\SageIntacctRestApi\Response\SageApiResponse;
use Dprmc\SageIntacctRestApi\Response\SageXmlReportResponse;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;

final class SageXmlReportClient
{
    private const GATEWAY = 'https://api.intacct.com/ia/xml/xmlgw.phtml';

    public function __construct(
        private readonly SageIntacctClient $client,
        private readonly string $senderId,
        private readonly string $senderPassword,
        private readonly ClientInterface $httpClient = new Client(),
    ) {
        if (trim($senderId) === '' || trim($senderPassword) === '') {
            throw new InvalidArgumentException('Sage XML sender credentials are required.');
        }
    }

    /**
     * Return the definition by default. Set returnDef to false to run the report.
     * @param array<string, mixed> $arguments Named prompts, including nested date ranges.
     */
    public function readReport(
        string $report,
        bool $interactive = false,
        bool $returnDef = true,
        array $arguments = [],
        int $pageSize = 100,
    ): SageXmlReportResponse {
        if (trim($report) === '' || $pageSize < 1 || $pageSize > 1000) {
            throw new InvalidArgumentException('Enter a report name and a page size from 1 to 1000.');
        }
        if ($returnDef && $arguments !== []) {
            throw new InvalidArgumentException('Report arguments are only used when running a report.');
        }

        $document = new DOMDocument();
        $call = $document->createElement('readReport');
        if ($interactive) {
            $call->setAttribute('type', 'interactive');
        }
        if ($returnDef) {
            $call->setAttribute('returnDef', 'true');
        }
        $this->field($call, 'report', trim($report));
        if (!$returnDef) {
            $this->field($call, 'waitTime', '0');
            $this->field($call, 'pagesize', (string)$pageSize);
            if ($arguments !== []) {
                $this->arguments($this->field($call, 'arguments'), $arguments);
            }
        }

        return $this->execute($call);
    }

    public function readMore(string $reportId): SageXmlReportResponse
    {
        if (trim($reportId) === '') {
            throw new InvalidArgumentException('A Sage report ID is required.');
        }
        $document = new DOMDocument();
        $call = $document->createElement('readMore');
        $this->field($call, 'reportId', $reportId);

        return $this->execute($call, $reportId);
    }

    private function arguments(DOMElement $parent, array $values, int $depth = 0): void
    {
        foreach ($values as $name => $value) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D', $name)) {
                throw new InvalidArgumentException('Use Sage field names as argument keys.');
            }
            if (is_array($value) && $value !== [] && $depth === 0) {
                $this->arguments($this->field($parent, $name), $value, $depth + 1);
            } elseif (is_scalar($value)) {
                $this->field($parent, $name, is_bool($value) ? ($value ? 'true' : 'false') : (string)$value);
            } else {
                throw new InvalidArgumentException('Use scalar argument values or a single level of named subfields.');
            }
        }
    }

    private function field(DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        $element = $parent->ownerDocument->createElement($name);
        if ($value !== null) {
            if (!preg_match('/^[\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*$/uD', $value)) {
                throw new InvalidArgumentException('Invalid characters in an XML field.');
            }
            $element->appendChild($parent->ownerDocument->createTextNode($value));
        }
        $parent->appendChild($element);

        return $element;
    }

    private function execute(DOMElement $call, string $reportId = ''): SageXmlReportResponse
    {
        $response = $this->client->get('/services/core/session/id');
        $session = $response instanceof SageApiResponse ? ($response->result()['sessionId'] ?? null) : null;
        if (!is_string($session) || trim($session) === '') {
            throw new SageIntacctRequestException('Sage did not return an XML session.', 200);
        }

        // Verify the session in its own request and use only an Intacct regional gateway.
        $document = new DOMDocument();
        $data = $this->request(self::GATEWAY, $session, $document->createElement('getAPISession'));
        $xpath = new DOMXPath($data->ownerDocument);
        $endpoint = $xpath->evaluate('string(api/endpoint)', $data);
        $verified = $xpath->evaluate('string(api/sessionid)', $data);
        if ($verified === '' || !preg_match('~^https://[a-z0-9-]+\.intacct\.com/ia/xml/xmlgw\.phtml$~iD', $endpoint)) {
            throw new SageIntacctRequestException('Sage returned an invalid XML session or endpoint.', 200);
        }

        return new SageXmlReportResponse($this->request($endpoint, $verified, $call), $reportId);
    }

    private function request(string $endpoint, string $session, DOMElement $call): DOMElement
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElement('request');
        $document->appendChild($root);
        $control = $this->field($root, 'control');
        $id = bin2hex(random_bytes(16));
        $this->field($control, 'senderid', $this->senderId);
        $this->field($control, 'password', $this->senderPassword);
        $this->field($control, 'controlid', $id);
        $this->field($control, 'uniqueid', 'false');
        $this->field($control, 'dtdversion', '3.0');
        $operation = $this->field($root, 'operation');
        $this->field($this->field($operation, 'authentication'), 'sessionid', $session);
        $function = $this->field($this->field($operation, 'content'), 'function');
        $function->setAttribute('controlid', $id);
        $function->appendChild($document->importNode($call, true));

        try {
            $response = $this->httpClient->request('POST', $endpoint, [
                'headers' => ['Content-Type' => 'application/xml', 'Accept' => 'application/xml'],
                'body' => $document->saveXML(),
                'allow_redirects' => false,
                'http_errors' => false,
                'connect_timeout' => 10,
                'timeout' => 35,
            ]);
            $xml = (string)$response->getBody();
        } catch (GuzzleException) {
            // A transport exception may carry the request envelope and sender password.
            throw new SageIntacctRequestException('Could not reach the Sage XML gateway.', 0);
        }

        $status = $response->getStatusCode();
        $reply = new DOMDocument();
        if ($status < 200 || $status >= 300 || $xml === '' || stripos($xml, '<!DOCTYPE') !== false
            || !@$reply->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $reply->doctype !== null) {
            throw new SageIntacctRequestException('Invalid response from the Sage XML gateway.', $status);
        }

        $xpath = new DOMXPath($reply);
        foreach (['control', 'operation/authentication', 'operation/result'] as $step) {
            if ($xpath->evaluate("string(/response/$step/status)") !== 'success') {
                $code = $xpath->evaluate('string((//errormessage/error/errorno)[1])');
                throw new SageIntacctRequestException(
                    "Sage XML $step failed.",
                    $status,
                    errorCode: preg_match('/^[a-zA-Z0-9_.-]{1,40}$/D', $code) ? $code : null,
                );
            }
        }
        $data = $xpath->query('/response/operation/result/data')->item(0);
        if (!$data instanceof DOMElement) {
            throw new SageIntacctRequestException('Missing Sage XML result data.', $status);
        }

        return $data;
    }
}
