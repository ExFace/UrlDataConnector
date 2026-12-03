<?php
namespace exface\UrlDataConnector\Facades;

use exface\Core\DataTypes\StringDataType;
use exface\Core\DataTypes\JsonDataType;
use exface\Core\DataTypes\UrlDataType;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade;
use exface\Core\Factories\DataConnectionFactory;
use exface\UrlDataConnector\DataConnectors\HttpConnector;
use exface\UrlDataConnector\Psr7DataQuery;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Starts Swagger UI for an OpenAPI compatible data connection.
 *
 * Remote definitions are requested without credentials first. If that request fails,
 * the configured connection is used, including its authentication and headers.
 * Authenticated definitions are inlined so credentials never need to reach the browser.
 * If both requests fail, the facade's normal error handling reports the connection error.
 * 
 * Supported URLs:
 * 
 * - `/api/swagger-ui/{connectionAlias}`
 */
class SwaggerUiFacade extends AbstractHttpFacade
{

    /**
     * @inheritDoc
     */
    protected function createResponse(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $innerPath = StringDataType::substringAfter($path, $this->getUrlRouteDefault() . '/');
        list($connectionAlias, $connectionPath) = explode('/', $innerPath, 2);
        $connection = DataConnectionFactory::createFromModel($this->getWorkbench(), $connectionAlias);
        if ($connection instanceof HttpConnector) {
            $openApiUrl = $connection->getSwaggerUrl();
            if ($openApiUrl) {
                $headers = $this->buildHeadersCommon();
                $headers['Content-Type'] = 'text/html';
                return new Response(200, $headers, $this->buildHtmlSwaggerUI($connection));
            } else {
                throw new UnexpectedValueException('Cannot start SwaggerUI for connection ' . $connectionAlias . ' - it does have a `swagger_url` configured');
            }
        } else {
            throw new UnexpectedValueException('Cannot start SwaggerUI for connection ' . $connectionAlias . ' - it does not use an HTTP connector');
        }
        return new Response(400, $this->buildHeadersCommon());
    }

    /**
     * @inheritDoc
     */
    public function getUrlRouteDefault(): string
    {
        return 'api/swagger-ui';
    }

    /**
     * Creates HTML that initiates Swagger UI for the given connection.
     *
     * @param HttpConnector $connection
     * @return string HTML
     */
    protected function buildHtmlSwaggerUI(HttpConnector $connection): string
    {
        $siteRoot = $this->getWorkbench()->getUrl();
        $swaggerUI = $siteRoot . 'vendor/npm-asset/swagger-ui-dist';

        $openApiSrc = $this->buildOpenApiSource($connection, new Client(), $siteRoot);

        return <<<HTML
        <!-- HTML for static distribution bundle build -->
        <!DOCTYPE html>
        <html lang='en'>
          <head>
            <meta charset='UTF-8'>
            <title>Swagger UI</title>
            <link rel='stylesheet' type='text/css' href='{$swaggerUI}/swagger-ui.css' />
            <link rel='stylesheet' type='text/css' href='{$swaggerUI}/index.css' />
            <link rel='icon' type='image/png' href='{$swaggerUI}/favicon-32x32.png' sizes='32x32' />
            <link rel='icon' type='image/png' href='{$swaggerUI}/favicon-16x16.png' sizes='16x16' />
          </head>
          
          <body>
            <div id='swagger-ui'></div>
            <script src='{$swaggerUI}/swagger-ui-bundle.js' charset='UTF-8'> </script>
            <script src='{$swaggerUI}/swagger-ui-standalone-preset.js' charset='UTF-8'> </script>
            <script>
                window.onload = function() {
                //<editor-fold desc='Changeable Configuration Block'>
                
                // Initialize Swagger UI
                window.ui = SwaggerUIBundle({
                        {$openApiSrc},
                        dom_id: '#swagger-ui',
                        deepLinking: true,
                        defaultModelsExpandDepth: 4,
                        showExtensions: true,
                        presets: [
                            SwaggerUIBundle.presets.apis,
                            SwaggerUIStandalonePreset
                        ],
                        plugins: [
                            SwaggerUIBundle.plugins.DownloadUrl
                        ],
                        layout: 'StandaloneLayout'
                    });
                    
                    //</editor-fold>
                };
            </script>
          </body>
        </html>
HTML;
    }

    /**
     * Loads a remote definition anonymously, retrying through the connection on HTTP failure.
     *
     * Only anonymous, CORS-accessible responses may be fetched again by the browser.
     * Connection errors propagate to the facade's standard logging and error response.
     *
     * @param HttpConnector $connection
     * @param ClientInterface $httpClient Client without connection credentials
     * @param string $siteRoot
     * @return string Swagger UI configuration property
     */
    protected function buildOpenApiSource(HttpConnector $connection, ClientInterface $httpClient, string $siteRoot): string
    {
        $openapiUrl = $connection->getSwaggerUrl();
        $request = new Request('GET', $openapiUrl);
        $usedConnection = false;
        try {
            $plainRequest = $request->withUri(UriResolver::resolve(new Uri($siteRoot), $request->getUri()));
            $response = $httpClient->send($plainRequest);
        } catch (GuzzleException $e) {
            $query = $connection->query(new Psr7DataQuery($request));
            $response = $query->getResponse();
            if ($response === null) {
                throw new UnexpectedValueException('The connection returned no OpenAPI definition response.', null, $e);
            }
            $usedConnection = true;
        }

        $sameSite = ! UrlDataType::isAbsolute($openapiUrl) || StringDataType::startsWith($openapiUrl, $siteRoot);
        if (! $usedConnection && ($sameSite || $this->isAccessibleFromSwaggerUi($response, $siteRoot))) {
            return 'url: ' . JsonDataType::encodeJson($openapiUrl);
        }

        // Re-encoding validates JSON and escapes script-closing tags before embedding it in HTML.
        return 'spec: ' . JsonDataType::encodeJson(JsonDataType::decodeJson((string) $response->getBody(), false));
    }
    
    /**
     * Returns true if the HTTP response will be loadable by SwaggerUI according to cross-origin (CORS) policies.
     *
     * SwaggerUI fetches the OpenAPI spec via the browser's fetch API, so the response must carry a permissive
     * `Access-Control-Allow-Origin` header. The method checks whether that header is either the wildcard `*`
     * (any origin allowed) or explicitly contains the origin of the workbench installation (scheme + host +
     * non-default port), which is the origin the browser will send when SwaggerUI makes the request.
     *
     * If the header is absent or names a different origin, the browser will block the response and this method
     * returns false — in that case the caller should fetch the spec server-side and inline it instead.
     *
     * @param ResponseInterface $response HTTP response received from the OpenAPI spec URL
     * @param string $siteRoot Base URL of the workbench installation (used to derive the SwaggerUI origin)
     * @return bool
     */
    protected function isAccessibleFromSwaggerUi(ResponseInterface $response, string $siteRoot): bool
    {
        $rootUri = new Uri($siteRoot);
        $origin = $rootUri->getScheme() . '://' . $rootUri->getHost();
        // Include non-default port in the origin, as browsers do
        $port = $rootUri->getPort();
        if ($port !== null) {
            $origin .= ':' . $port;
        }

        // Access-Control-Allow-Origin is the header browsers enforce for cross-origin fetch requests.
        // See https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Access-Control-Allow-Origin
        $acao = $response->getHeaderLine('Access-Control-Allow-Origin');
        return $acao === '*' || $acao === $origin;
    }
}