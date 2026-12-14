<?php
namespace exface\UrlDataConnector\AI\Tools;

use axenox\GenAI\Common\AbstractAiTool;
use axenox\GenAI\Exceptions\AiToolRuntimeError;
use axenox\GenAI\Interfaces\AiTaskHandlerInterface;
use axenox\GenAI\Interfaces\AiToolResultInterface;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\MarkdownDataType;
use exface\Core\DataTypes\MimeTypeDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\DataSources\DataConnectionNotFoundError;
use exface\Core\Exceptions\DataSources\DataSourceHasNoConnectionError;
use exface\Core\Factories\DataSourceFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Interfaces\DataTypes\DataTypeInterface;
use exface\Core\Interfaces\Exceptions\ExceptionInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\UrlDataConnector\AI\AiToolResultHttpResponse;
use exface\UrlDataConnector\AI\Common\WebRequestPolicy;
use exface\UrlDataConnector\Psr7DataQuery;
use exface\UrlDataConnector\Interfaces\HttpConnectionInterface;
use exface\UrlDataConnector\Interfaces\Psr7DataQueryInterface;
use exface\Core\Exceptions\RuntimeException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Give an AI agent access to selected endpoints on one configured HTTP data source.
 * 
 * ## Choose a data source
 * 
 * Set `data_source` to a data source alias. The connection supplies the base URL,
 * credentials, and default headers. Use the built-in HTTP connector or a custom
 * HTTP connector that runs the request validator and honors the per-query options.
 * Custom connectors may not honor these settings. If the connector reports that
 * it returned a debug response, the tool marks it as simulated.
 * If the data source has no connection or its connection cannot be found, the tool
 * LLM and MCP adapters advertise a disabled warning instead of preventing the agent from starting.
 * Other connection initialization failures also disable only this tool, with a
 * different warning. Check the workbench logs for the underlying error.
 * The regular description remains separate and follows the warning in adapter output.
 * 
 * ## Allow specific requests
 * 
 * The agent supplies a method and a relative path, not a full URL. With the base URL
 * `https://api.example.com/v1/`, the path `products/42` refers to
 * `https://api.example.com/v1/products/42`.
 * An empty path addresses the base directory itself. A query value can be a
 * single value or a list: `{"tag":["new","sale"]}` sends `tag=new&tag=sale`.
 * A body, when needed, is a string. For JSON, pass the JSON text as the body.
 * 
 * Both method and path must be allowed. When you set another allowlist, at
 * least one rule in that list must match. Use exact strings or PHP regular
 * expressions delimited by `~`. Query rules check the final encoded query,
 * including fixed connection parameters. Parameter rules check every decoded
 * `name=value` pair, including repeated parameters. Use `[""]` to require an
 * empty query or body.
 * 
 * Redirects are off by default. If enabled, the destination must stay under
 * the same base URL and pass the same rules.
 * 
 * ## Choose what the model receives
 * 
 * The default response format, `text`, shows UTF-8 plain text or JSON inline,
 * unless the server marks the body as a file attachment. Results can include
 * `Content-Type`, `Content-Language`, and `Retry-After`. Use
 * `response_headers_to_remove` to hide any of these.
 * 
 * Use `response_format: "attachment"` to pass a file to the model, not to the
 * user. Set `response_attachment_types_allowed` to enable specific MIME types.
 * The model adapter must support tool-result attachments. Choose endpoints
 * that only return data you can share with the model.
 * 
 * ## Set limits and handle errors
 * 
 * `response_max_bytes` limits the response body in both formats (64 KiB by
 * default). For example, `"timeout_connect": 2` and
 * `"timeout_response": 15` set shorter timeouts, in seconds.
 * HTTPS certificates are verified unless `verify_ssl` is set to `false`.
 * Set `"throw_http_errors": true` to report HTTP 4xx and 5xx statuses as
 * tool errors instead of returning the filtered response in text mode.
 * Attachment mode always requires a complete, successful response.
 * 
 * ## Examples
 * 
 * ### Read a product list as JSON
 * 
 * Configure the tool to allow `GET` on the product list and individual product
 * paths. The optional `limit` query parameter can be between 1 and 99.
 * 
 * ```json
 * {
 *   "alias": "\\exface\\UrlDataConnector\\AI\\Tools\\WebRequestTool",
 *   "data_source": "example.Shop.ProductsApi",
 *   "request_methods_allowed": ["GET"],
 *   "request_paths_allowed": ["products", "~^products/[0-9]+$~"],
 *   "request_query_params_allowed": ["~^limit=[1-9][0-9]?$~"],
 *   "request_bodies_allowed": [""],
 *   "request_headers": {"Accept": "application/json"},
 *   "response_headers_to_remove": ["Retry-After"]
 * }
 * 
 * ```
 * 
 * Example tool call:
 * 
 * ```json
 * {"method": "GET", "path": "products", "query": {"limit": 20}}
 * 
 * ```
 * 
 * ### Download a PDF for the model to read
 * 
 * Configure the tool to allow `GET` on report paths, accept only PDF
 * attachments, and limit downloads to 1 MiB.
 * 
 * ```json
 * {
 *   "alias": "\\exface\\UrlDataConnector\\AI\\Tools\\WebRequestTool",
 *   "data_source": "example.Reporting.ReportsApi",
 *   "response_max_bytes": 1048576,
 *   "request_methods_allowed": ["GET"],
 *   "request_paths_allowed": ["~^reports/[0-9]+$~"],
 *   "request_bodies_allowed": [""],
 *   "request_headers": {"Accept": "application/pdf"},
 *   "response_attachment_types_allowed": ["application/pdf"]
 * }
 * 
 * ```
 * 
 * The agent requests a PDF attachment instead of an inline text response:
 * 
 * ```json
 * {"method": "GET", "path": "reports/42", "response_format": "attachment"}
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 */
class WebRequestTool extends AbstractAiTool
{
    protected const FORMAT_TEXT = 'text';
    protected const FORMAT_ATTACHMENT = 'attachment';
    protected const DEFAULT_METHODS = [];
    protected const DEFAULT_PATHS = [];
    protected const ALLOW_ODATA_PATH_SYNTAX = false;

    private string $dataSource = '';
    private ?array $methods = null;
    private ?array $paths = null;
    private ?array $queries = null;
    private ?array $queryParams = null;
    private ?array $bodies = null;
    private array $headers = [];
    private array $responseHeadersToRemove = [];
    private array $responseAttachmentTypesAllowed = [];
    private bool $allowRedirects = false;
    private bool $verifySsl = true;
    private bool $throwHttpErrors = false;
    private int $responseMaxBytes = 65536;
    private float $timeoutResponse = 30;
    private float $timeoutConnect = 10;

    private ?HttpConnectionInterface $httpConnection = null;

    /**
     * {@inheritDoc}
     * @see AbstractAiTool::isDisabled()
     */
    public function isDisabled(): bool
    {
        return parent::isDisabled() || $this->getHttpConnection() === null;
    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::invoke()
     */
    public function invoke(AiTaskHandlerInterface $agent, TaskInterface $prompt, array $arguments): AiToolResultInterface
    {
        if (! is_string($arguments[0] ?? null) || ! is_string($arguments[1] ?? null)
            || (isset($arguments[4]) && ! is_string($arguments[4]))
            || (isset($arguments[5]) && ! is_string($arguments[5]))) {
            throw new AiToolRuntimeError($this, $prompt, 'Method, path, body, and response format must be strings.');
        }
        return $this->request(
            $prompt,
            $arguments[0],
            $arguments[1],
            $arguments[2] ?? null,
            $arguments[3] ?? null,
            $arguments[4] ?? null,
            $arguments[5] ?? self::FORMAT_TEXT
        );
    }

    /**
     * Builds and runs the HTTP query for built-in or specialized tool arguments.
     */
    final protected function request(TaskInterface $prompt, string $method, string $path, mixed $query = null, mixed $headers = null, ?string $body = null, string $responseFormat = self::FORMAT_TEXT): AiToolResultHttpResponse
    {
        if (! in_array($responseFormat, [self::FORMAT_TEXT, self::FORMAT_ATTACHMENT], true)) {
            throw new AiToolRuntimeError($this, $prompt, 'Response format must be "text" or "attachment".');
        }
        if ($responseFormat === self::FORMAT_ATTACHMENT && $this->responseAttachmentTypesAllowed === []) {
            throw new AiToolRuntimeError($this, $prompt, 'This tool is not configured to return attachments.');
        }
        $policy = new WebRequestPolicy(static::ALLOW_ODATA_PATH_SYNTAX);
        try {
            $policy->checkEndpoint(strtoupper($method), $path, $this->methods ?? static::DEFAULT_METHODS, $this->paths ?? static::DEFAULT_PATHS);
            $query = $this->readMap($query);
            $headers = $this->readMap($headers);
        } catch (InvalidArgumentException | \JsonException $error) {
            throw new AiToolRuntimeError($this, $prompt, $error instanceof \JsonException ? 'Query and headers must be valid JSON objects.' : $error->getMessage());
        }

        $connection = $this->getHttpConnectionForRequest($prompt);
        try {
            $request = $policy->buildRequest((string) $connection->getUrl(), $method, $path, $query, $headers, $this->headers, $body);
        } catch (InvalidArgumentException $error) {
            throw new AiToolRuntimeError($this, $prompt, $error->getMessage());
        } catch (\InvalidArgumentException $error) {
            throw new AiToolRuntimeError($this, $prompt, 'Invalid HTTP request URL, headers, or values.');
        }

        return $this->executeRequest($prompt, $connection, $policy, $request, $path, $responseFormat);
    }

    /**
     * Returns the cached connection, disabling the tool if initialization fails.
     *
     * @return HttpConnectionInterface|null
     */
    protected function getHttpConnection(): ?HttpConnectionInterface
    {
        if (parent::isDisabled()) {
            return null;
        }
        if ($this->httpConnection === null) {
            try {
                $this->httpConnection = $this->loadHttpConnection();
            } catch (DataSourceHasNoConnectionError | DataConnectionNotFoundError $error) {
                $this->getWorkbench()->getLogger()->logException($error, LoggerInterface::WARNING);
                $this->setDisabled(true, 'data source "' . $this->dataSource
                    . '" does not have a connection. Configure its connection to enable this tool.');
            } catch (\Throwable $error) {
                $this->getWorkbench()->getLogger()->logException($error, LoggerInterface::WARNING);
                $this->setDisabled(true, 'its data source connection could not be initialized. '
                    . 'Check the workbench logs and correct the connection configuration to enable this tool.');
            }
        }
        return $this->httpConnection;
    }

    /**
     * Loads and validates the connector for this tool's configured data source.
     *
     * @return HttpConnectionInterface
     */
    protected function loadHttpConnection(): HttpConnectionInterface
    {
        if (trim($this->dataSource) === '') {
            throw new InvalidArgumentException('Tool "' . $this->getName() . '" does not point to a data source - set data_source in tool configuration.');
        }
        $connection = DataSourceFactory::createFromModel($this->getWorkbench(), $this->dataSource)->getConnection();
        if (! $connection instanceof HttpConnectionInterface) {
            throw new InvalidArgumentException('The configured data source must use an HTTP connector.');
        }
        return $connection;
    }

    /**
     * Reports connection configuration failures in the context of a tool call.
     */
    final protected function getHttpConnectionForRequest(TaskInterface $prompt): HttpConnectionInterface
    {
        if ($this->isDisabled()) {
            throw new AiToolRuntimeError($this, $prompt, 'This tool is disabled because ' . $this->getDisabledReason());
        }
        return $this->getHttpConnection();
    }

    /**
     * Runs a validated request, including the fixed metadata GET used by WebAPITool.
     */
    final protected function executeRequest(TaskInterface $prompt, HttpConnectionInterface $connection, WebRequestPolicy $policy, RequestInterface $request, string $path, string $responseFormat, bool $metadata = false): AiToolResultHttpResponse
    {
        [$response, $explanation] = $this->fetchResponse($prompt, $connection, $policy, $request, $path, $metadata);
        return $this->renderResponse($prompt, $policy, $response, $responseFormat, $explanation, $metadata);
    }

    /**
     * Sends the validated request and returns the response and any connector notice.
     *
     * @return array{ResponseInterface, ?string}
     */
    final protected function fetchResponse(TaskInterface $prompt, HttpConnectionInterface $connection, WebRequestPolicy $policy, RequestInterface $request, string $path, bool $metadata = false): array
    {
        $dataQuery = new Psr7DataQuery($request);
        $dataQuery->setUriFixed($metadata);
        $dataQuery->setRequestValidator(function (RequestInterface $effective) use ($policy, $request, $prompt, $metadata): void {
            try {
                if ($metadata && $effective->getUri()->getQuery() !== $request->getUri()->getQuery()) {
                    throw new InvalidArgumentException('The connector changed the metadata URL.');
                }
                $policy->checkEffectiveRequest(
                    $request,
                    $effective,
                    $metadata ? null : $this->queries,
                    $metadata ? null : $this->queryParams,
                    $metadata ? [''] : $this->bodies
                );
            } catch (InvalidArgumentException $error) {
                throw new AiToolRuntimeError($this, $prompt, $error->getMessage());
            }
        });
        try {
            $options = $this->buildRequestOptions($policy, $request, $path);
            if ($metadata) {
                $options['allow_redirects'] = false;
            }
            $dataQuery->setRequestOptions($options);
            $result = $connection->query($dataQuery);
        } catch (AiToolRuntimeError $error) {
            throw $error;
        } catch (ExceptionInterface | \GuzzleHttp\Exception\GuzzleException $error) {
            throw new AiToolRuntimeError($this, $prompt, 'The HTTP connector could not complete the request.', null, $error);
        }
        if (! $result instanceof Psr7DataQueryInterface || ($response = $result->getResponse()) === null) {
            throw new AiToolRuntimeError($this, $prompt, 'The connector did not return an HTTP response.');
        }
        if ($metadata && ($response->getStatusCode() !== 200 || $response->getBody()->getSize() === 0)) {
            throw new AiToolRuntimeError($this, $prompt, 'Expected a complete API metadata document; received HTTP ' . $response->getStatusCode() . '.');
        }
        return [$response, $dataQuery->getResponseExplanation()];
    }

    /**
     * Applies the same output filters and limits to live and cached responses.
     */
    final protected function renderResponse(TaskInterface $prompt, WebRequestPolicy $policy, ResponseInterface $response, string $responseFormat, ?string $explanation, bool $metadata = false): AiToolResultHttpResponse
    {
        if ($responseFormat === self::FORMAT_ATTACHMENT) {
            try {
                return AiToolResultHttpResponse::fromAttachment(
                    $this->getWorkbench(),
                    $this->getReturnDataType(),
                    $response,
                    $this->responseAttachmentTypesAllowed,
                    $this->responseMaxBytes,
                    $explanation
                );
            } catch (InvalidArgumentException $error) {
                throw new AiToolRuntimeError($this, $prompt, $error->getMessage());
            }
        }
        return AiToolResultHttpResponse::fromResponse(
            $this->getWorkbench(),
            $this->getReturnDataType(),
            $response,
            fn(string $name): bool => $policy->matches($name, $this->responseHeadersToRemove),
            $this->responseMaxBytes,
            $explanation,
            $metadata
        );
    }

    /**
     * Builds the tool's transport options and caps bytes across the whole redirect chain.
     *
     * @return array<string, mixed>
     */
    protected function buildRequestOptions(WebRequestPolicy $policy, RequestInterface $original, string $path): array
    {
        $resource = fopen('php://temp', 'w+b');
        if ($resource === false) {
            throw new RuntimeException('Could not open a temporary stream for the HTTP response.');
        }
        $stream = Utils::streamFor($resource);
        $remaining = $this->responseMaxBytes;
        return [
            'allow_redirects' => $this->allowRedirects ? [
                // Keep the method and body on 301/302 instead of letting Guzzle turn a POST into a GET.
                'strict' => true,
                'on_redirect' => function (RequestInterface $request, ResponseInterface $response, UriInterface $uri) use ($policy, $original, $path, $resource): void {
                    // Guzzle calls this before following the redirect. It supplies the previous
                    // request and the new URI, not the next request, so build a copy to validate.
                    $redirect = $request->withUri($uri);
                    // A 303 still drops the body and usually changes the method to GET, even in
                    // strict mode. Check the method and body Guzzle will actually send next.
                    if ($response->getStatusCode() === 303) {
                        $method = in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true) ? $request->getMethod() : 'GET';
                        $redirect = $redirect->withMethod($method)->withBody(Utils::streamFor(''));
                    }
                    // Check each hop against the original base URL and the tool's allowlists.
                    $policy->checkRedirect($original, $redirect, $path, $this->methods ?? static::DEFAULT_METHODS, $this->paths ?? static::DEFAULT_PATHS, $this->queries, $this->queryParams, $this->bodies);
                    // Discard the redirect response body so it cannot mix with the final body.
                    // Do not refund its bytes: the download limit covers the whole redirect chain.
                    if (! ftruncate($resource, 0) || ! rewind($resource)) {
                        throw new RuntimeException('Could not reset the response stream before following the redirect.');
                    }
                },
            ] : false,
            'verify' => $this->verifySsl,
            'http_errors' => $this->throwHttpErrors,
            'timeout' => $this->timeoutResponse,
            'connect_timeout' => $this->timeoutConnect,
            'sink' => FnStream::decorate($stream, [
                'write' => static function (string $contents) use ($stream, &$remaining): int {
                    if (strlen($contents) > $remaining) {
                        throw new RuntimeException('HTTP response exceeded the tool byte limit.');
                    }
                    $written = $stream->write($contents);
                    $remaining -= $written;
                    return $written;
                },
            ]),
        ];
    }

    /**
     * Reads a JSON object or a map supplied by the tool runner.
     */
    private function readMap(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value)) {
            $value = json_decode($value, false, 16, JSON_THROW_ON_ERROR);
        }
        if ($value instanceof \stdClass) {
            return get_object_vars($value);
        }
        if (is_array($value) && ($value === [] || ! array_is_list($value))) {
            return $value;
        }
        throw new InvalidArgumentException('Query and headers must be objects.');
    }

    /**
     * {@inheritDoc}
     * @see AbstractAiTool::getArgumentsTemplates()
     */
    protected static function getArgumentsTemplates(WorkbenchInterface $workbench): array
    {
        $tool = new self($workbench);
        $json = new UxonObject(['alias' => 'exface.Core.Json']);
        return [
            (new ServiceParameter($tool))
                ->setName('method')
                ->setRequired(true)
                ->setDescription('HTTP method, such as GET.'),
            (new ServiceParameter($tool))
                ->setName('path')
                ->setRequired(true)
                ->setDescription('Path relative to the configured connection, without a leading slash or query.'),
            (new ServiceParameter($tool))
                ->setName('query')
                ->setDataType($json)
                ->setDescription('Optional object mapping query names to scalar values or lists of scalar values.'),
            (new ServiceParameter($tool))
                ->setName('headers')
                ->setDataType($json)
                ->setDescription('Optional response-format or conditional request headers. Do not send credentials or cookies.'),
            (new ServiceParameter($tool))
                ->setName('body')
                ->setDescription('Optional request body as text.'),
            (new ServiceParameter($tool))
                ->setName('response_format')
                ->setDefaultValue(self::FORMAT_TEXT)
                ->setDescription('Use "text" for an inline response or "attachment" to pass an allowed file to the model.'),
        ];
    }

    /**
     * {@inheritDoc}
     * @see \axenox\GenAI\Interfaces\AiToolInterface::getReturnDataType()
     */
    public function getReturnDataType(): DataTypeInterface
    {
        return DataTypeFactory::createFromPrototype($this->getWorkbench(), MarkdownDataType::class);
    }

    /**
     * Choose the HTTP data source this tool can access.
     * 
     * Enter the full data source alias, such as `example.Shop.ProductsApi`.
     * Its connection supplies the base URL, credentials, and default headers.
     * Use the built-in HTTP connector or a custom HTTP connector that runs the
     * request validator and honors the tool's transport settings.
     *
     * @uxon-property data_source
     * @uxon-type metamodel:data_source
     * @uxon-required true
     */
    protected function setDataSource(string $value): self
    {
        $this->dataSource = $value;
        return $this;
    }

    /**
     * Choose which HTTP methods the agent can use.
     * 
     * Write method names in uppercase. A method must match at least one entry.
     * Use exact names or regular expressions between `~` characters. An empty
     * list allows no methods. To allow only `GET`:
     * 
     * ```json
     * {
     *   "request_methods_allowed": ["GET"]
     * }
     * 
     * ```
     * 
     * @uxon-property request_methods_allowed
     * @uxon-type string[]
     * @uxon-required true
     * @uxon-template ["GET"]
     */
    protected function setRequestMethodsAllowed(UxonObject $value): self
    {
        $this->methods = (new WebRequestPolicy())->validateRules($value->toArray());
        return $this;
    }

    /**
     * Choose which paths the agent can access under the connection's base URL.
     * 
     * Write paths without a leading slash or query string. A path must match at
     * least one entry. Use exact paths or regular expressions between `~`
     * characters. An empty list allows no paths; use `[""]` to allow only the
     * base directory. This example allows the product list and paths like `products/42`:
     * 
     * ```json
     * {
     *   "request_paths_allowed": ["products", "~^products/[0-9]+$~"]
     * }
     * 
     * ```
     * 
     * @uxon-property request_paths_allowed
     * @uxon-type string[]
     * @uxon-required true
     * @uxon-template ["products"]
     */
    protected function setRequestPathsAllowed(UxonObject $value): self
    {
        $this->paths = (new WebRequestPolicy())->validateRules($value->toArray());
        return $this;
    }

    /**
     * Restrict the full URL query string as it will be sent.
     * 
     * Match the text after `?`, including fixed connection parameters. Exact
     * strings must match the order and URL encoding. You can also use regular
     * expressions between `~` characters. Omit this property to skip the check.
     * An empty list rejects every query; use `[""]` to require no query string.
     * This example allows either no query string or exactly `limit=20`:
     * 
     * ```json
     * {
     *   "request_queries_allowed": ["", "limit=20"]
     * }
     * 
     * ```
     * 
     * @uxon-property request_queries_allowed
     * @uxon-type string[]
     * @uxon-template [""]
     */
    protected function setRequestQueriesAllowed(UxonObject $value): self
    {
        $this->queries = (new WebRequestPolicy())->validateRules($value->toArray());
        return $this;
    }

    /**
     * Restrict which query parameter names and values can be sent.
     * 
     * Every parameter must match at least one entry, including repeated
     * parameters and fixed parameters from the connection. Write entries as
     * `name=value`, using decoded text (for example, spaces rather than `%20`).
     * Use exact strings or regular expressions between `~` characters. Omit
     * this property to skip the check, or use `[]` to allow no parameters.
     * This example allows `sort=name` and limits from 1 to 99:
     * 
     * ```json
     * {
     *   "request_query_params_allowed": ["sort=name", "~^limit=[1-9][0-9]?$~"]
     * }
     * 
     * ```
     * 
     * @uxon-property request_query_params_allowed
     * @uxon-type string[]
     * @uxon-template ["sort=name"]
     */
    protected function setRequestQueryParamsAllowed(UxonObject $value): self
    {
        $this->queryParams = (new WebRequestPolicy())->validateRules($value->toArray());
        return $this;
    }

    /**
     * Restrict what the agent can send in the request body.
     * 
     * Use exact strings or regular expressions between `~` characters. Rules
     * check the body as text, so whitespace matters for exact JSON matches.
     * Omit this property to skip the check. An empty list rejects every body,
     * including an empty one. To allow only requests without a body:
     * 
     * ```json
     * {
     *   "request_bodies_allowed": [""]
     * }
     * 
     * ```
     * 
     * @uxon-property request_bodies_allowed
     * @uxon-type string[]
     * @uxon-template [""]
     */
    protected function setRequestBodiesAllowed(UxonObject $value): self
    {
        $this->bodies = (new WebRequestPolicy())->validateRules($value->toArray());
        return $this;
    }

    /**
     * Set request headers that the agent cannot override.
     * 
     * Header names are matched without regard to case. For example, set
     * `Accept` to ask the API for JSON even if the agent requests another format.
     * Set credentials on the data connection, not here.
     * 
     * ```json
     * {
     *   "request_headers": {"Accept": "application/json"}
     * }
     * 
     * ```
     * 
     * @uxon-property request_headers
     * @uxon-type object
     * @uxon-template {"Accept":"application/json"}
     */
    protected function setRequestHeaders(UxonObject $value): self
    {
        $this->headers = $value->toArray();
        return $this;
    }

    /**
     * Hide additional response headers from the agent.
     * 
     * Only `Content-Type`, `Content-Language`, and `Retry-After` can be shown
     * by default. To hide any of these, use exact names (case does not matter)
     * or regular expressions between `~` characters. Regular expressions are
     * matched against lowercase names. This example hides `Retry-After` and
     * `Content-Language`:
     * 
     * ```json
     * {
     *   "response_headers_to_remove": ["Retry-After", "~^content-language$~"]
     * }
     * 
     * ```
     * 
     * @uxon-property response_headers_to_remove
     * @uxon-type string[]
     * @uxon-template ["Retry-After"]
     */
    protected function setResponseHeadersToRemove(UxonObject $value): self
    {
        $this->responseHeadersToRemove = array_map(
            static fn(string $rule): string => str_starts_with($rule, '~') ? $rule : strtolower($rule),
            (new WebRequestPolicy())->validateRules($value->toArray())
        );
        return $this;
    }

    /**
     * Choose which file types the agent can receive as attachments.
     * 
     * List exact MIME types, such as `application/pdf` or `image/png`.
     * Leave the list empty to disable attachments. The file contents must match
     * an allowed type. Only allow files that may be shared with the model provider.
     * 
     * ```json
     * {
     *   "response_attachment_types_allowed": ["application/pdf", "image/png"]
     * }
     * 
     * ```
     * 
     * @uxon-property response_attachment_types_allowed
     * @uxon-type string[]
     * @uxon-default []
     * @uxon-template ["application/pdf"]
     */
    protected function setResponseAttachmentTypesAllowed(UxonObject $value): self
    {
        $types = [];
        foreach ($value->toArray() as $type) {
            if (! is_string($type) || ! preg_match('#\A[a-z0-9][a-z0-9.+_-]*/[a-z0-9][a-z0-9.+_-]*\z#i', $type)
                || ! MimeTypeDataType::isValidMimeType(strtolower($type))) {
                throw new InvalidArgumentException('Use exact MIME types for response attachments.');
            }
            $types[] = strtolower($type);
        }
        $this->responseAttachmentTypesAllowed = $types;
        return $this;
    }

    /**
     * Choose whether the tool follows redirects.
     * 
     * Keep this off if the agent should receive the redirect response directly.
     * For example, set `"allow_redirects": true` if an approved endpoint redirects
     * to another approved path. Each redirect must stay within the connection's
     * base URL and pass all the configured request rules.
     * 
     * @uxon-property allow_redirects
     * @uxon-type boolean
     * @uxon-default false
     */
    protected function setAllowRedirects(bool $value): self
    {
        $this->allowRedirects = $value;
        return $this;
    }

    /**
     * Check the server's certificate when making HTTPS requests.
     * 
     * Keep this enabled so the tool can confirm it is talking to the intended
     * server. Use a trusted certificate on the server rather than turning off this check.
     * 
     * @uxon-property verify_ssl
     * @uxon-type boolean
     * @uxon-default true
     */
    protected function setVerifySsl(bool $value): self
    {
        $this->verifySsl = $value;
        return $this;
    }

    /**
     * Choose how the tool handles HTTP error status codes.
     * 
     * In text mode, leave this off to let the agent read the filtered response for statuses
     * such as `404 Not Found`. Set `"throw_http_errors": true` to report HTTP
     * 4xx and 5xx statuses as tool errors instead. Attachment mode requires a
     * complete, successful response regardless of this setting.
     * 
     * @uxon-property throw_http_errors
     * @uxon-type boolean
     * @uxon-default false
     */
    protected function setThrowHttpErrors(bool $value): self
    {
        $this->throwHttpErrors = $value;
        return $this;
    }

    /**
     * Limit how many response body bytes the tool can download.
     * 
     * Use a positive whole number. For example, `"response_max_bytes": 16384`
     * limits the download to 16 KiB. Bodies received while following redirects
     * also count against the limit.
     * 
     * @uxon-property response_max_bytes
     * @uxon-type integer
     * @uxon-default 65536
     */
    protected function setResponseMaxBytes(int $value): self
    {
        if ($value < 1) {
            throw new InvalidArgumentException('response_max_bytes must be greater than zero.');
        }
        $this->responseMaxBytes = $value;
        return $this;
    }

    /**
     * Returns the maximum response body size in bytes.
     */
    final protected function getResponseMaxBytes(): int
    {
        return $this->responseMaxBytes;
    }

    /**
     * Limit the time for each HTTP transfer, including the time to connect.
     * 
     * Enter seconds. For example, `"timeout_response": 15` allows up to 15
     * seconds per transfer, including each redirect. Use `0` to turn off this limit.
     * 
     * @uxon-property timeout_response
     * @uxon-type number
     * @uxon-default 30
     */
    protected function setTimeoutResponse(float $value): self
    {
        if (! is_finite($value) || $value < 0) {
            throw new InvalidArgumentException('timeout_response must be a non-negative number of seconds.');
        }
        $this->timeoutResponse = $value;
        return $this;
    }

    /**
     * Limit how long the tool waits to connect to the server.
     * 
     * Enter seconds. For example, `"timeout_connect": 2` allows up to two
     * seconds to establish a connection. Use `0` to turn off this limit.
     * 
     * @uxon-property timeout_connect
     * @uxon-type number
     * @uxon-default 10
     */
    protected function setTimeoutConnect(float $value): self
    {
        if (! is_finite($value) || $value < 0) {
            throw new InvalidArgumentException('timeout_connect must be a non-negative number of seconds.');
        }
        $this->timeoutConnect = $value;
        return $this;
    }
}