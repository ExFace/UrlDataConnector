<?php
namespace exface\UrlDataConnector\Tests\PHPUnit\Unit\AI;

use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\DataTypeFactory;
use exface\UrlDataConnector\AI\AiToolResultHttpResponse;
use exface\UrlDataConnector\AI\Common\WebRequestPolicy;
use exface\UrlDataConnector\AI\Tools\WebRequestTool;
use exface\UrlDataConnector\DataConnectors\HttpConnector;
use exface\UrlDataConnector\Psr7DataQuery;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Exercises the request and response boundaries without making network calls.
 */
final class WebRequestToolTest extends TestCase
{
    /**
     * Binds the request to the base path and tests every repeated parameter.
     */
    public function testValidatesRepeatedParametersAndDesignerHeaderWins(): void
    {
        $policy = new WebRequestPolicy();
        $request = $policy->buildRequest('https://api.example.test/v1/', 'GET', 'products', ['tag' => ['new', 'sale']], ['Accept' => 'text/plain'], ['accept' => 'application/json'], null);
        self::assertSame('https://api.example.test/v1/products?tag=new&tag=sale', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        $policy->checkEffectiveRequest($request, $request, ['tag=new&tag=sale'], ['~^tag=(new|sale)$~'], ['']);

        $effective = $request->withUri($request->getUri()->withQuery('tag=new&tag=unknown'));
        $this->expectException(InvalidArgumentException::class);
        $policy->checkEffectiveRequest($request, $effective, null, ['~^tag=(new|sale)$~'], null);
    }

    /**
     * Rejects a connector rewrite that would send to a different path.
     */
    public function testRejectsChangedDestination(): void
    {
        $policy = new WebRequestPolicy();
        $request = $policy->buildRequest('https://api.example.test/v1/', 'GET', 'products', [], [], [], null);
        $this->expectException(InvalidArgumentException::class);
        $policy->checkEffectiveRequest($request, $request->withUri($request->getUri()->withPath('/v2/products')), null, null, null);
    }

    /**
     * Limits cumulative response writes to the configured byte count.
     */
    public function testRejectsResponseAtOneByteOverLimit(): void
    {
        $limit = 65536;
        $sink = $this->buildToolOptions(['response_max_bytes' => $limit])['sink'];
        self::assertSame($limit, $sink->write(str_repeat('x', $limit)));
        $this->expectException(RuntimeException::class);
        $sink->write('x');
    }

    /**
     * Keeps a simulation notice and printable body without leaking hidden headers.
     */
    public function testRendersOnlyAllowedResponseContent(): void
    {
        $workbench = new Workbench();
        $result = AiToolResultHttpResponse::fromResponse(
            $workbench,
            DataTypeFactory::createFromPrototype($workbench, MarkdownDataType::class),
            new Response(200, ['Content-Type' => 'text/plain', 'Retry-After' => '120', 'Set-Cookie' => 'private'], "```\nVisible"),
            static fn(string $name): bool => $name === 'retry-after',
            65536,
            'Simulated response.'
        );
        self::assertStringContainsString('Simulated response.', $result->getValue());
        self::assertStringContainsString('Content-Type', $result->getValue());
        self::assertStringContainsString("````text\n```\nVisible\n````", $result->getValue());
        self::assertStringNotContainsString('Retry-After', $result->getValue());
        self::assertStringNotContainsString('private', $result->getValue());
    }

    /**
     * Uses the regular connector query path without making a network request.
     */
    public function testQueryAppliesConnectorDefaultsBeforeReturningSimulatedResponse(): void
    {
        $workbench = new Workbench();
        $selector = new DataConnectorSelector($workbench, '\\' . HttpConnector::class);
        $connector = new class($selector) extends HttpConnector {
            /**
             * Sets an empty mock transport so this test fails if the connector attempts to send.
             */
            public function useMockTransport(): void
            {
                $this->setClient(new Client([
                    'headers' => ['Accept' => 'application/json'],
                    'handler' => HandlerStack::create(new MockHandler()),
                ]));
            }
        };
        $connector->useMockTransport();
        $connector->setFixedUrlParams('&format=json');
        $connector->setDebug(true)->setDebugResponse(new UxonObject(['status' => 404, 'body' => 'Missing']));

        $request = (new WebRequestPolicy())->buildRequest('https://api.example.test/', 'GET', 'products', [], [], [], null);
        $query = new Psr7DataQuery($request);
        $query->setRequestOptions(['http_errors' => false]);
        $query->setRequestValidator(static function (RequestInterface $effective): void {
            self::assertSame('format=json', $effective->getUri()->getQuery());
            self::assertSame('application/json', $effective->getHeaderLine('Accept'));
        });
        self::assertSame($query, $connector->query($query));
        self::assertSame(404, $query->getResponse()->getStatusCode());
        self::assertStringContainsString('Simulated response', $query->getResponseExplanation());
    }

    /**
     * Configured redirects accept approved endpoints and reject other origins.
     */
    public function testRedirectsAreCheckedBeforeDispatch(): void
    {
        $options = $this->buildToolOptions([
            'allow_redirects' => true,
            'request_methods_allowed' => ['GET'],
            'request_paths_allowed' => ['products', 'catalog'],
        ]);
        $request = new \GuzzleHttp\Psr7\Request('GET', 'https://api.example.test/v1/products');
        $allowed = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(302, ['Location' => '/v1/catalog']),
            new Response(200, [], 'catalog'),
        ]))]);
        self::assertSame('catalog', (string) $allowed->send($request, $options)->getBody());

        $blocked = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(302, ['Location' => 'https://other.example.test/v1/catalog']),
        ]))]);
        $this->expectException(InvalidArgumentException::class);
        $blocked->send($request, $options);
    }

    /**
     * Tool UXON values control the timeouts and byte limit passed to the HTTP client.
     */
    public function testConfiguredLimitsReachTransport(): void
    {
        $options = $this->buildToolOptions(['timeout_connect' => 1.5, 'timeout_response' => 7, 'response_max_bytes' => 3]);
        $handler = new MockHandler([static function (RequestInterface $request, array $options): Response {
            self::assertSame(1.5, $options['connect_timeout']);
            self::assertSame(7.0, $options['timeout']);
            return new Response(200, [], '1234');
        }]);
        $client = new Client(['handler' => HandlerStack::create($handler)]);
        $this->expectException(RuntimeException::class);
        $client->get('https://api.example.test/v1/products', $options);
    }

    /**
     * Preserves the defaults and allows explicit overrides for TLS checks and HTTP errors.
     */
    public function testConfiguredTlsAndHttpErrorBehaviorReachesTransport(): void
    {
        $handler = new MockHandler([
            static function (RequestInterface $request, array $options): Response {
                self::assertTrue($options['verify']);
                return new Response(404);
            },
            static function (RequestInterface $request, array $options): Response {
                self::assertFalse($options['verify']);
                return new Response(404);
            },
        ]);
        $client = new Client(['handler' => HandlerStack::create($handler)]);
        $url = 'https://api.example.test/v1/products';
        self::assertSame(404, $client->get($url, $this->buildToolOptions([]))->getStatusCode());

        $this->expectException(ClientException::class);
        $client->get($url, $this->buildToolOptions(['verify_ssl' => false, 'throw_http_errors' => true]));
    }

    /**
     * Keeps a downloaded text file out of Markdown and returns the original bytes as an attachment.
     */
    public function testAttachmentFormatReturnsFileInsteadOfInlineBody(): void
    {
        $workbench = new Workbench();
        $type = DataTypeFactory::createFromPrototype($workbench, MarkdownDataType::class);
        $contents = 'File contents for the model.';
        $response = new Response(200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="server-name.txt"',
        ], $contents);

        $text = AiToolResultHttpResponse::fromResponse($workbench, $type, $response, static fn(): bool => false, strlen($contents));
        self::assertStringNotContainsString($contents, $text->getValue());
        self::assertSame([], $text->getAttachments());

        $result = AiToolResultHttpResponse::fromAttachment($workbench, $type, $response, ['text/plain'], strlen($contents));
        self::assertStringNotContainsString($contents, $result->getValue());
        self::assertCount(1, $result->getAttachments());
        $file = $result->getAttachments()[0];
        self::assertSame('response.txt', $file->getFilename());
        self::assertSame('text/plain', $file->getMimetype());
        self::assertSame($contents, $file->read());
    }

    /**
     * Rejects a response that claims to be an allowed PDF but is actually plain text.
     */
    public function testAttachmentRejectsMismatchedFileType(): void
    {
        $workbench = new Workbench();
        $type = DataTypeFactory::createFromPrototype($workbench, MarkdownDataType::class);
        $response = new Response(200, ['Content-Type' => 'application/pdf'], 'Not a PDF.');
        $this->expectException(InvalidArgumentException::class);
        AiToolResultHttpResponse::fromAttachment($workbench, $type, $response, ['application/pdf'], 1024);
    }

    /**
     * Applies the same size limit to a response that did not pass through the live transport.
     */
    public function testAttachmentRejectsOversizedResponse(): void
    {
        $workbench = new Workbench();
        $type = DataTypeFactory::createFromPrototype($workbench, MarkdownDataType::class);
        $response = new Response(200, ['Content-Type' => 'text/plain'], 'abcd');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeded the byte limit');
        AiToolResultHttpResponse::fromAttachment($workbench, $type, $response, ['text/plain'], 3);
    }

    /**
     * Builds options from UXON without resolving a data source.
     *
     * @return array<string, mixed>
     */
    private function buildToolOptions(array $config): array
    {
        $tool = new class(new Workbench(), new UxonObject($config)) extends WebRequestTool {
            /**
             * Exposes the options without sending the request.
             */
            public function createOptions(): array
            {
                $policy = new WebRequestPolicy();
                $request = $policy->buildRequest('https://api.example.test/v1/', 'GET', 'products', [], [], [], null);
                return $this->buildRequestOptions($policy, $request, 'products');
            }
        };
        return $tool->createOptions();
    }
}
