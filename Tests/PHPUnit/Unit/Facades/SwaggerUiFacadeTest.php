<?php
namespace exface\UrlDataConnector\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\Selectors\FacadeSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Exceptions\DataTypes\DataTypeCastingError;
use exface\UrlDataConnector\DataConnectors\HttpConnector;
use exface\UrlDataConnector\Exceptions\HttpConnectorRequestError;
use exface\UrlDataConnector\Facades\SwaggerUiFacade;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Tests definition loading with real connector preparation and mocked HTTP transports.
 */
final class SwaggerUiFacadeTest extends TestCase
{
    /**
     * Public definitions do not use connection credentials or change browser loading.
     */
    public function testPublicDefinitionDoesNotUseConnection(): void
    {
        $connection = $this->createConnection(new MockHandler());
        $plain = new MockHandler([
            static function (RequestInterface $request): Response {
                self::assertFalse($request->hasHeader('X-API-KEY'));
                return new Response(200, ['Access-Control-Allow-Origin' => '*'], '{"openapi":"3.0.0"}');
            },
        ]);

        self::assertSame(
            'url: "https:\/\/api.example.test\/openapi.json"',
            $this->buildSource($connection, $plain)
        );
    }

    /**
     * Successful public responses without CORS headers remain usable as inline definitions.
     */
    public function testPublicDefinitionWithoutCorsIsInlined(): void
    {
        $connection = $this->createConnection(new MockHandler());
        $source = $this->buildSource($connection, new MockHandler([
            new Response(200, [], '{"openapi":"3.0.0","paths":{}}'),
        ]));

        self::assertSame('spec: {"openapi":"3.0.0","paths":{}}', $source);
    }

    /**
     * A denied public request retries with connector headers and never sends credentials to Swagger UI.
     */
    public function testForbiddenDefinitionRetriesWithConnectionHeadersAndStaysInline(): void
    {
        $order = [];
        $connection = $this->createConnection(new MockHandler([
            static function (RequestInterface $request) use (&$order): Response {
                $order[] = 'connection';
                self::assertSame('test-api-key', $request->getHeaderLine('X-API-KEY'));
                self::assertSame('https://api.example.test/openapi.json?format=json', (string) $request->getUri());
                return new Response(200, ['Access-Control-Allow-Origin' => '*'], '{"openapi":"3.0.0","info":{"description":"</script>"},"paths":{}}');
            },
        ]));
        $connection->setFixedUrlParams('format=json');
        $plain = new MockHandler([
            static function (RequestInterface $request) use (&$order): Response {
                $order[] = 'plain';
                self::assertFalse($request->hasHeader('X-API-KEY'));
                self::assertSame('https://api.example.test/openapi.json', (string) $request->getUri());
                return new Response(403);
            },
        ]);

        $source = $this->buildSource($connection, $plain);

        self::assertSame(['plain', 'connection'], $order);
        self::assertStringStartsWith('spec: ', $source);
        self::assertStringNotContainsString('test-api-key', $source);
        self::assertStringNotContainsString('</script>', $source);
        self::assertSame(
            ['openapi' => '3.0.0', 'info' => ['description' => '</script>'], 'paths' => []],
            json_decode(substr($source, 6), true)
        );
    }

    /**
     * A failed authenticated retry propagates the connector error instead of returning a browser URL.
     */
    public function testBothRequestsFailWithConnectionError(): void
    {
        $connection = $this->createConnection(new MockHandler([new Response(403, [], 'Access denied')]));

        $this->expectException(HttpConnectorRequestError::class);
        $this->buildSource($connection, new MockHandler([new Response(403)]));
    }

    /**
     * Invalid inline definitions produce an explicit parsing error.
     */
    public function testInvalidInlineDefinitionIsReported(): void
    {
        $connection = $this->createConnection(new MockHandler([new Response(200, [], '<html>Login</html>')]));

        $this->expectException(DataTypeCastingError::class);
        $this->buildSource($connection, new MockHandler([new Response(403)]));
    }

    /**
     * Creates a real connector with an in-memory transport, without connecting to a live service.
     */
    private function createConnection(MockHandler $handler): HttpConnector
    {
        $connection = new class(
            new DataConnectorSelector(new Workbench(), '\\' . HttpConnector::class),
            new UxonObject(['headers' => ['X-API-KEY' => 'test-api-key']])
        ) extends HttpConnector {
            /**
             * Replaces only the HTTP transport and retains the configured default headers.
             */
            public function useMockTransport(MockHandler $handler): void
            {
                $this->setClient(new Client([
                    'headers' => $this->getHeaders(),
                    'handler' => HandlerStack::create($handler),
                ]));
            }
        };
        $connection->setUrl('https://api.example.test/');
        $connection->setSwaggerUrl('https://api.example.test/openapi.json');
        $connection->useMockTransport($handler);
        return $connection;
    }

    /**
     * Exercises the protected source builder, not the metamodel-dependent HTTP facade lifecycle.
     */
    private function buildSource(HttpConnector $connection, MockHandler $plain): string
    {
        $facade = new SwaggerUiFacade(new FacadeSelector(new Workbench(), '\\' . SwaggerUiFacade::class));
        $method = new \ReflectionMethod(SwaggerUiFacade::class, 'buildOpenApiSource');
        $method->setAccessible(true);
        return $method->invoke(
            $facade,
            $connection,
            new Client(['handler' => HandlerStack::create($plain)]),
            'http://localhost/exface/'
        );
    }
}
