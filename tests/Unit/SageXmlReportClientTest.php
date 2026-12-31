<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use Dprmc\SageIntacctRestApi\Auth\InMemoryTokenStore;
use Dprmc\SageIntacctRestApi\Auth\OAuthToken;
use Dprmc\SageIntacctRestApi\Auth\OAuthTokenProvider;
use Dprmc\SageIntacctRestApi\Auth\SageOAuthConfig;
use Dprmc\SageIntacctRestApi\Exception\SageIntacctRequestException;
use Dprmc\SageIntacctRestApi\Http\SageIntacctClient;
use Dprmc\SageIntacctRestApi\Services\SageXmlReportClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SageXmlReportClientTest extends TestCase
{
    private array $history = [];

    public function test_interactive_definition_uses_verified_session_and_preserves_paths(): void
    {
        $client = $this->client($this->xmlResponse('<report_definition><OBJECT>AP_DETAIL</OBJECT><COLUMNS>'
            . '<COLUMN><LABEL>Amount</LABEL><PATH>AMOUNT</PATH><FULLPATH>AP_DETAIL.AMOUNT</FULLPATH></COLUMN>'
            . '<COLUMN><LABEL>Amount</LABEL><PATH>AMOUNT</PATH><FULLPATH>AP_RECORD.AMOUNT</FULLPATH></COLUMN>'
            . '</COLUMNS></report_definition>'));
        $response = $client->readReport('Bills & <fees>', interactive: true);
        self::assertSame('AP_DETAIL', $response->object);
        self::assertSame(['AP_DETAIL.AMOUNT', 'AP_RECORD.AMOUNT'], array_column($response->columns, 'fullPath'));
        self::assertStringNotContainsString('private-control', $response->dataXml);
        self::assertCount(3, $this->history);
        self::assertSame('/ia/api/v1/services/core/session/id', $this->history[0]['request']->getUri()->getPath());
        self::assertStringContainsString('<getAPISession/>', (string)$this->history[1]['request']->getBody());
        $request = $this->history[2]['request'];
        self::assertSame('na12.intacct.com', $request->getUri()->getHost());
        self::assertSame('application/xml', $request->getHeaderLine('Content-Type'));
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertFalse($this->history[2]['options']['allow_redirects']);
        $xml = (string)$request->getBody();
        self::assertStringContainsString('<sessionid>verified-session</sessionid>', $xml);
        self::assertStringContainsString('<readReport type="interactive" returnDef="true">', $xml);
        self::assertStringContainsString('<report>Bills &amp; &lt;fees&gt;</report>', $xml);
    }

    public function test_original_definition_keeps_prompts_even_without_columns(): void
    {
        $client = $this->client($this->xmlResponse('<report_definition><PARAMETERS><PARAMETER><NAME>PERIOD</NAME></PARAMETER></PARAMETERS></report_definition>'));
        $response = $client->readReport('Bills');
        self::assertSame([], $response->columns);
        self::assertStringContainsString('PERIOD', $response->dataXml);
        self::assertStringContainsString('<readReport returnDef="true"><report>Bills</report>', (string)$this->history[2]['request']->getBody());
    }

    public function test_run_and_read_more(): void
    {
        $client = $this->client($this->xmlResponse('<report_results><REPORTID>abc</REPORTID><STATUS>PENDING</STATUS></report_results>'));
        $job = $client->readReport('Bills', returnDef: false, arguments: ['APBILL.DATE' => ['FROM_DATE' => '01/01/2026']], pageSize: 10);
        self::assertSame('PENDING', $job->status);
        $xml = (string)$this->history[2]['request']->getBody();
        self::assertStringContainsString('<pagesize>10</pagesize>', $xml);
        self::assertStringContainsString('<APBILL.DATE><FROM_DATE>01/01/2026</FROM_DATE></APBILL.DATE>', $xml);
        self::assertStringNotContainsString('returnDef', $xml);
        $page = $this->client($this->xmlResponse('<row>first</row>', 'numremaining="5"'))->readMore($job->reportId);
        self::assertSame(5, $page->remaining);
        self::assertStringContainsString('<readMore><reportId>abc</reportId></readMore>', (string)$this->history[5]['request']->getBody());
    }

    public function test_read_more_keeps_the_job_across_pending_data_pages_and_completion(): void
    {
        $pending = $this->client($this->xmlResponse(
            '<report><data><STATUS>PENDING</STATUS></data></report>',
            'count="0" totalcount="0" numremaining="0"'
        ))->readMore('job');
        self::assertSame('PENDING', $pending->status);
        self::assertSame('job', $pending->reportId);
        self::assertTrue($pending->hasMore());
        self::assertSame([], $pending->rows);

        $page = $this->client($this->xmlResponse(
            '<report><data><AMOUNT>0.00</AMOUNT><AMOUNT_1/><STATUS>PENDING</STATUS></data>'
            . '<data><AMOUNT>-1.50</AMOUNT><AMOUNT_1>1.50</AMOUNT_1><STATUS>Paid</STATUS></data>'
            . '<STATUS>DONE</STATUS></report>', 'count="2" totalcount="3" numremaining="1"'
        ))->readMore($pending->reportId);
        self::assertSame('DONE', $page->status);
        self::assertTrue($page->hasMore());
        self::assertSame(3, $page->totalCount);
        self::assertSame(['AMOUNT' => '0.00', 'AMOUNT_1' => '', 'STATUS' => 'PENDING'], $page->rows[0]);
        self::assertSame('1.50', $page->rows[1]['AMOUNT_1']);

        $last = $this->client($this->xmlResponse(
            '<report><data><MEMO>A &amp; B</MEMO></data><STATUS>DONE</STATUS></report>',
            'count="1" totalcount="3" numremaining="0"'
        ))->readMore($page->reportId);
        self::assertSame('A & B', $last->rows[0]['MEMO']);
        self::assertFalse($last->hasMore());

        $empty = $this->client($this->xmlResponse(
            '<report><data><STATUS>DONE</STATUS></data></report>', 'count="0"'
        ))->readMore('empty');
        self::assertSame([], $empty->rows);
        self::assertFalse($empty->hasMore());
    }

    public function test_invalid_inputs_are_rejected_before_connecting(): void
    {
        $client = $this->client($this->xmlResponse(''));
        foreach ([[''], ['report', false, false, ['bad><name' => 'value']], ['report', false, false, [], 1001]] as $input) {
            try {
                $client->readReport(...$input);
                self::fail('Expected invalid input.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->history);
            }
        }
    }

    public function test_untrusted_gateway_is_rejected_before_sending_the_report(): void
    {
        $client = $this->client($this->xmlResponse(''), 'https://na12.intacct.com.example.org/ia/xml/xmlgw.phtml');
        $this->expectException(SageIntacctRequestException::class);
        try {
            $client->readReport('Bills');
        } finally {
            self::assertCount(2, $this->history);
        }
    }

    public function test_rejects_invalid_xml_and_redacts_error_details(): void
    {
        foreach ([
            new Response(302, ['Location' => 'https://example.org']),
            new Response(200, [], '<broken>'),
            new Response(200, [], '<!DOCTYPE response><response/>'),
            new Response(200, [], '<response><control><status>failure</status></control><errormessage><error>'
                . '<errorno>GW-123</errorno><description>secret-value</description></error></errormessage></response>'),
        ] as $i => $reply) {
            try {
                $this->client($reply)->readReport('Bills');
                self::fail('Expected an XML request failure.');
            } catch (SageIntacctRequestException $error) {
                self::assertSame([], $error->errorPayload);
                self::assertStringNotContainsString('secret-value', $error->getMessage());
                self::assertSame($i === 3 ? 'GW-123' : null, $error->errorCode);
            }
        }
    }

    private function xmlResponse(string $xml, string $attributes = ''): Response
    {
        return new Response(200, [], '<response><control><status>success</status><senderid>private-control</senderid></control>'
            . '<operation><authentication><status>success</status></authentication><result><status>success</status>'
            . "<data $attributes>$xml</data></result></operation></response>");
    }

    private function client(Response $reply, string $url = 'https://na12.intacct.com/ia/xml/xmlgw.phtml'): SageXmlReportClient
    {
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"ia::result":{"sessionId":"initial-session"}}'),
            $this->xmlResponse("<api><sessionid>verified-session</sessionid><endpoint>$url</endpoint></api>"),
            $reply,
        ]));
        $stack->push(Middleware::history($this->history));
        $http = new Client(['handler' => $stack]);
        $store = new InMemoryTokenStore();
        $store->put(new OAuthToken('access', null, new DateTimeImmutable('+1 hour')));
        $provider = new OAuthTokenProvider(new SageOAuthConfig('client', 'secret'), $store);

        return new SageXmlReportClient(new SageIntacctClient($provider, httpClient: $http), 'sender', 'pass', $http);
    }
}
