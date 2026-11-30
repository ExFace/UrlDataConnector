<?php
namespace exface\UrlDataConnector;

use Closure;
use exface\Core\CommonLogic\DataQueries\AbstractDataQuery;
use exface\UrlDataConnector\Interfaces\Psr7DataQueryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\UriInterface;
use Psr\Http\Message\StreamInterface;
use exface\Core\Widgets\DebugMessage;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\CommonLogic\Debugger\HttpMessageDebugger;

class Psr7DataQuery extends AbstractDataQuery implements Psr7DataQueryInterface
{

    private $request;

    private $response;
    
    private $fixedUrl = false;

    private array $requestOptions = [];

    private ?Closure $requestValidator = null;

    private ?string $responseExplanation = null;
    
    /**
     * Returns a fully instantiated data query with a PSR-7 request.
     * This is a shortcut for "new Psr7DataQuery(new Request)".
     *
     * @param string $method            
     * @param string|UriInterface $uri            
     * @param array $headers            
     * @param string|StreamInterface $body            
     * @param string $version            
     * @return \exface\UrlDataConnector\Psr7DataQuery
     */
    public static function createRequest($method, $uri, array $headers = [], $body = null, $version = '1.1')
    {
        $request = new Request($method, $uri, $headers, $body, $version);
        return new self($request);
    }

    /**
     * Wraps a PSR-7 request in a data query, which can be used with the HttpDataConnector
     *
     * @param RequestInterface $request            
     */
    public function __construct(RequestInterface $request)
    {
        $this->setRequest($request);
    }

    /**
     * {@inheritDoc}
     * @see Psr7DataQueryInterface::getRequest()
     */
    public function getRequest() : RequestInterface
    {
        return $this->request;
    }

    /**
     *
     * @param RequestInterface $value            
     * @return \exface\UrlDataConnector\Psr7DataQuery
     */
    public function setRequest(RequestInterface $value)
    {
        $this->request = $value;
        return $this;
    }

    /**
     * Sets transport options for this query without changing the connection.
     *
     * HttpConnector passes these options to Guzzle. Options set here override
     * the client's defaults for this request. Calling this method again replaces
     * the previous options; pass an empty array to use the client's defaults.
     *
     * For example, limit the request to 15 seconds, disable redirects, and
     * return HTTP 4xx and 5xx responses instead of throwing for their status:
     *
     * ```php
     * $query->setRequestOptions([
     *     'timeout' => 15,
     *     'allow_redirects' => false,
     *     'http_errors' => false,
     * ]);
     * ```
     *
     * @param array<string, mixed> $options Guzzle request options, keyed by option name.
     * @return self This query, for method chaining.
     * @link https://docs.guzzlephp.org/en/stable/request-options.html Full list of Guzzle request options.
     */
    public function setRequestOptions(array $options): self
    {
        $this->requestOptions = $options;
        return $this;
    }

    /**
     * Returns only the options supplied by the query creator.
     *
     * @return array<string, mixed>
     */
    public function getRequestOptions(): array
    {
        return $this->requestOptions;
    }

    /**
     * Registers a callback that throws if the prepared request must not be sent.
     *
     * @param Closure(RequestInterface): void $validator
     */
    public function setRequestValidator(Closure $validator): self
    {
        $this->requestValidator = $validator;
        return $this;
    }

    /**
     * Indicates whether the query creator supplied a request validator.
     *
     * @return bool True if a validator has been registered.
     */
    public function hasRequestValidator(): bool
    {
        return $this->requestValidator !== null;
    }

    /**
     * Runs the caller's validator after connector preparation, before dispatch.
     *
     * Does nothing if no validator was registered. Exceptions from the validator
     * propagate to the caller so the connector can stop the request.
     *
     * @param RequestInterface $request The prepared request the connector is about to send.
     * @return void
     * @throws \Throwable If the registered validator rejects the request or fails.
     */
    public function validateRequest(RequestInterface $request): void
    {
        if ($this->requestValidator !== null) {
            ($this->requestValidator)($request);
        }
    }

    /**
     * Records why a response was simulated or why the connector skipped the request.
     *
     * @param string $explanation A message describing what happened instead of a live request.
     * @return self This query, for method chaining.
     */
    public function setResponseExplanation(string $explanation): self
    {
        $this->responseExplanation = $explanation;
        return $this;
    }

    /**
     * Returns the connector's explanation, if any.
     *
     * @return string|null The explanation, or null if none was recorded.
     */
    public function getResponseExplanation(): ?string
    {
        return $this->responseExplanation;
    }

    /**
     * {@inheritDoc}
     * @see Psr7DataQueryInterface::getResponse()
     */
    public function getResponse() : ?ResponseInterface
    {
        return $this->response;
    }

    /**
     *
     * @param ResponseInterface $value            
     * @return \exface\UrlDataConnector\Psr7DataQuery
     */
    public function setResponse(ResponseInterface $value)
    {
        $this->response = $value;
        return $this;
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\DataQueries\AbstractDataQuery::createDebugWidget()
     */
    public function createDebugWidget(DebugMessage $debug_widget)
    {
        if (null !== $request = $this->getRequest()) {
            $renderer = new HttpMessageDebugger($request, $this->getResponse(), 'Data request', 'Data response');
            $debug_widget = $renderer->createDebugWidget($debug_widget);
        }
        
        return $debug_widget;
    }
    
    /**
     * @return boolean
     */
    public function isUriFixed()
    {
        return $this->fixedUrl;
    }

    /**
     * @param boolean $fixedUrl
     * @return Psr7DataQuery
     */
    public function setUriFixed($true_or_false)
    {
        $this->fixedUrl = BooleanDataType::cast($true_or_false);
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\DataQueries\AbstractDataQuery::toString()
     */
    public function toString($prettify = true)
    {
        return $this->getRequest()->getUri()->__toString();
    }
}