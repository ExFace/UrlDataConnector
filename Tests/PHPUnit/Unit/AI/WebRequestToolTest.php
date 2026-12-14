<?php
namespace exface\UrlDataConnector\Tests\PHPUnit\Unit\AI;

use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataSources\DataSourceInterface;
use exface\Core\Interfaces\DataSources\ModelLoaderInterface;
use exface\Core\Interfaces\Events\EventManagerInterface;
use exface\Core\Interfaces\Model\ModelInterface;
use exface\Core\Interfaces\Security\AuthenticationTokenInterface;
use exface\Core\Interfaces\Security\SecurityManagerInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\WorkbenchCacheInterface;
use exface\UrlDataConnector\AI\AiToolResultHttpResponse;
use exface\UrlDataConnector\AI\Common\WebRequestPolicy;
use exface\UrlDataConnector\AI\Tools\WebRequestTool;
use exface\UrlDataConnector\AI\Tools\WebAPITool;
use exface\UrlDataConnector\DataConnectors\HttpConnector;
use exface\UrlDataConnector\DataConnectors\OData4Connector;
use exface\UrlDataConnector\Interfaces\HttpApiConnectionInterface;
use exface\UrlDataConnector\Interfaces\HttpConnectionInterface;
use exface\UrlDataConnector\Psr7DataQuery;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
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
     * Fetches the exact advertised OData URL, then uses a base-relative entity path.
     */
    #[DataProvider('metadataCacheSettings')]
    public function testApiFetchesMetadataAndCallsAllowedODataRoute(array $config, int $ttl): void
    {
        $metadataUrl = 'https://api.example.test/docs/$metadata?version=4';
        $document = '<edmx:Edmx xmlns:edmx="http://docs.oasis-open.org/odata/ns/edmx"/>';
        $workbench = $this->createPartialMock(Workbench::class, ['model', 'eventManager', 'getCache', 'getSecurity']);
        $security = $this->createStub(SecurityManagerInterface::class);
        $token = $this->createStub(AuthenticationTokenInterface::class);
        $token->method('getUsername')->willReturn('tester');
        $security->method('getAuthenticatedToken')->willReturn($token);
        $workbench->method('getSecurity')->willReturn($security);
        $cache = $this->createMock(WorkbenchCacheInterface::class);
        $workbench->expects($ttl === 0 ? self::never() : self::exactly(2))->method('getCache')->willReturn($cache);
        $entries = [];
        $cache->method('get')->willReturnCallback(static function (string $key) use (&$entries) {
            return $entries[$key] ?? null;
        });
        $cache->expects($ttl === 0 ? self::never() : self::once())->method('set')->willReturnCallback(
            static function (string $key, array $value, int $actualTtl) use (&$entries, $ttl): bool {
                self::assertSame($ttl, $actualTtl);
                $entries[$key] = $value;
                return true;
            }
        );
        $events = $this->createStub(EventManagerInterface::class);
        $events->method('dispatch')->willReturnArgument(0);
        $workbench->method('eventManager')->willReturn($events);
        $connector = new class(new DataConnectorSelector($workbench, '\\' . OData4Connector::class)) extends OData4Connector {
            public function useMockTransport(MockHandler $handler): void
            {
                $this->setClient(new Client(['handler' => HandlerStack::create($handler)]));
            }
        };
        $connector->setUrl('https://api.example.test/v1/');
        $connector->setMetadataUrl($metadataUrl);
        $connector->setFixedUrlParams('&format=json');
        $metadataResponse = static function (RequestInterface $request, array $options) use ($metadataUrl, $document): Response {
            self::assertSame($metadataUrl, (string) $request->getUri());
            self::assertFalse($options['allow_redirects']);
            return new Response(200, ['Content-Type' => 'application/xml', 'Content-Disposition' => 'attachment'], $document);
        };
        $handler = new MockHandler([
            ...array_fill(0, $ttl === 0 ? 2 : 1, $metadataResponse),
            static function (RequestInterface $request): Response {
                self::assertSame('https://api.example.test/v1/Products(42)?%24select=Name&format=json', (string) $request->getUri());
                return new Response(200, ['Content-Type' => 'application/json'], '{"Name":"Product"}');
            },
        ]);
        $connector->useMockTransport($handler);
        $tool = $this->buildApiTool($workbench, $connector, $config + [
            'request_paths_allowed' => ['Products(42)'],
            'allow_redirects' => true,
        ]);
        $agent = $this->createStub(AiTaskHandlerInterface::class);
        $prompt = $this->createStub(TaskInterface::class);

        self::assertStringContainsString('you must call this tool with exactly {"method":"GET","path":"' . $metadataUrl . '"}', $tool->getRules());
        self::assertStringContainsString('OData metadata', $tool->getRules());
        self::assertStringNotContainsString('configured prefix', $tool->getRules());
        $metadataArgs = $tool->normalizeArguments(['method' => 'GET', 'path' => $metadataUrl]);
        $firstResult = $tool->invoke($agent, $prompt, $metadataArgs)->getValue();
        self::assertStringContainsString($document, $firstResult);
        self::assertSame($firstResult, $tool->invoke($agent, $prompt, $metadataArgs)->getValue());
        self::assertStringContainsString("```json\n{\n  \"Name\": \"Product\"\n}\n```", $tool->invoke($agent, $prompt, ['GET', 'Products(42)', ['$select' => 'Name']])->getValue());
        self::assertCount(0, $handler);

        $this->expectException(AiToolRuntimeError::class);
        $this->expectExceptionMessage('The HTTP method or path is not allowed.');
        $tool->invoke($agent, $prompt, ['GET', 'Orders']);
    }

    /**
     * Covers the default lifetime, a custom lifetime, and uncached requests.
     */
    public static function metadataCacheSettings(): array
    {
        return [
            'default' => [[], 1800],
            'custom' => [['api_metadata_cache_time' => 60], 60],
            'disabled' => [['api_metadata_cache_time' => 0], 0],
        ];
    }

    /**
     * Rejects other absolute URLs and metadata requests with caller-supplied query parameters.
     */
    public function testApiRejectsModifiedMetadataRequests(): void
    {
        $workbench = $this->createPartialMock(Workbench::class, ['model']);
        $connector = $this->createMock(HttpApiConnectionInterface::class);
        $connector->method('getUrl')->willReturn('https://api.example.test/v1/');
        $connector->method('getMetadataUrl')->willReturn('https://api.example.test/openapi.json');
        $connector->expects(self::never())->method('query');
        $tool = $this->buildApiTool($workbench, $connector);
        $agent = $this->createStub(AiTaskHandlerInterface::class);
        $prompt = $this->createStub(TaskInterface::class);

        foreach ([
            ['GET', 'https://api.example.test/openapi.json?other=1'],
            ['GET', 'https://api.example.test/openapi.json', ['other' => 1]],
        ] as $arguments) {
            try {
                $tool->invoke($agent, $prompt, $arguments);
                self::fail('Expected the metadata request to be rejected.');
            } catch (AiToolRuntimeError $error) {
                self::assertStringContainsString('exact configured metadata URL', $error->getMessage());
            }
        }
    }

    /**
     * Formats complete JSON without changing values or exceeding the body limit.
     */
    public function testRendersJsonWithIndentationAndPreservesOriginalTokens(): void
    {
        $workbench = new Workbench();
        $type = DataTypeFactory::createFromPrototype($workbench, MarkdownDataType::class);
        $body = '{"id":9223372036854775808,"values":["\\"[]{} ```",{},[]]}';
        $response = new Response(200, ['Content-Type' => 'application/problem+json; charset=UTF-8'], $body);
        $result = AiToolResultHttpResponse::fromResponse($workbench, $type, $response, static fn(): bool => false, 1024);
        $formatted = <<<'JSON'
        ````json
        {
          "id": 9223372036854775808,
          "values": [
            "\"[]{} ```",
            {},
            []
          ]
        }
        ````
        JSON;
        self::assertStringContainsString(str_replace("\r\n", "\n", $formatted), $result->getValue());

        $bounded = AiToolResultHttpResponse::fromResponse($workbench, $type, $response, static fn(): bool => false, strlen($body));
        self::assertStringContainsString("````json\n" . $body . "\n````", $bounded->getValue());

        $invalid = new Response(200, ['Content-Type' => 'application/json'], '{"id":}');
        $result = AiToolResultHttpResponse::fromResponse($workbench, $type, $invalid, static fn(): bool => false, 1024);
        self::assertStringContainsString('Could not pretty-print JSON:', $result->getValue());
        self::assertStringContainsString("```text\n{\"id\":}\n```", $result->getValue());
    }

    public function testApiDisablesToolWithoutDataSource(): void
    {
        $workbench = new Workbench();
        $logger = $this->createMock(\exface\Core\Interfaces\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('logException')->with(
            self::callback(static fn(\Throwable $error): bool => $error instanceof InvalidArgumentException
                && $error->getMessage() === 'Tool "products_api" does not point to a data source - set data_source in tool configuration.'),
            \exface\Core\Interfaces\Log\LoggerInterface::WARNING
        );
        (new \ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $tool = new WebAPITool($workbench, new UxonObject(['name' => 'products_api']));

        self::assertTrue($tool->isDisabled());
        self::assertStringContainsString('its data source connection could not be initialized', $tool->getDisabledReason());
        self::assertNull($tool->getRules());
    }

    /**
     * Disables a tool whose metadata URL is not on the API origin.
     */
    public function testApiRequiresMetadataOnTheApiOrigin(): void
    {
        $workbench = $this->createPartialMock(Workbench::class, ['model']);
        $logger = $this->createMock(\exface\Core\Interfaces\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('logException')->with(
            self::callback(static fn(\Throwable $error): bool => $error instanceof InvalidArgumentException
                && str_contains($error->getMessage(), 'same scheme (HTTP or HTTPS), host, and port as the API base URL')),
            \exface\Core\Interfaces\Log\LoggerInterface::WARNING
        );
        (new \ReflectionProperty(Workbench::class, 'logger'))->setValue($workbench, $logger);
        $connector = new HttpConnector(new DataConnectorSelector($workbench, '\\' . HttpConnector::class));
        $connector->setUrl('https://api.example.test/v1/');
        $connector->setSwaggerUrl('http://api.example.test/openapi.json');
        $tool = $this->buildApiTool($workbench, $connector);

        self::assertNull($tool->getRules());
        self::assertTrue($tool->isDisabled());
        self::assertStringContainsString('its data source connection could not be initialized', $tool->getDisabledReason());
    }

    /**
     * Advertises only the explicitly configured request prefix.
     */
    public function testApiRulesUseOnlyTheConfiguredRequestBasePath(): void
    {
        $workbench = $this->createPartialMock(Workbench::class, ['model']);
        $connector = $this->createStub(HttpApiConnectionInterface::class);
        $connector->method('getUrl')->willReturn('https://api.example.test/api');
        $connector->method('getMetadataUrl')->willReturn('https://api.example.test/api/docs/openapi.json');
        $tool = $this->buildApiTool($workbench, $connector);

        self::assertStringNotContainsString('configured prefix', $tool->getRules());
        self::assertStringNotContainsString('metadata directory', $tool->getRules());

        $configuredTool = new WebAPITool($workbench, new UxonObject([
            'data_source' => 'example.Shop.ProductsApi',
            'request_base_path' => 'tickets/2',
        ]));
        self::assertStringContainsString('Include the configured prefix `tickets/2/` exactly once at the start of `path`.', $configuredTool->getRules());
    }

    private function buildApiTool(Workbench $workbench, HttpConnectionInterface $connection, array $config = []): WebAPITool
    {
        $source = $this->createStub(DataSourceInterface::class);
        $source->method('getConnection')->willReturn($connection);
        $loader = $this->createStub(ModelLoaderInterface::class);
        $loader->method('loadDataSource')->willReturn($source);
        $model = $this->createStub(ModelInterface::class);
        $model->method('getModelLoader')->willReturn($loader);
        $workbench->method('model')->willReturn($model);
        return new WebAPITool($workbench, new UxonObject(['data_source' => 'example.Shop.ProductsApi'] + $config));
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
