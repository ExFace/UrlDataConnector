<?php
namespace exface\UrlDataConnector\AI\Common;

use exface\Core\Exceptions\InvalidArgumentException;
use exface\UrlDataConnector\AI\Tools\WebRequestTool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;

/**
 * Builds and validates requests for {@see WebRequestTool}.
 *
 * The tool supplies the configured connection's base URL and the designer's
 * allowlists. This helper keeps the agent's path relative to that base URL and
 * applies the tool's header overrides. It does not send requests.
 *
 * Check the method and relative path with checkEndpoint() before building the
 * request with buildRequest(). For example, with base URL
 * `https://api.example.com/v1/`, allow `GET` and `products`, then build a
 * request for `products` with query `['limit' => 20]`. The request URI is
 * `https://api.example.com/v1/products?limit=20`.
 *
 * Register checkEffectiveRequest() via the query's request validator. Pass
 * both the original request and the prepared request so the check can catch
 * destination or method changes and apply the query and body rules after the
 * connector adds its fixed parameters. If redirects are enabled, call
 * checkRedirect() before following each hop.
 *
 * Validate configured lists with validateRules(). Entries are exact strings
 * or `~`-delimited regular expressions, such as `~^limit=[1-9][0-9]?$~`.
 * Pass null to skip an optional query or body check, or `['']` to allow only
 * empty text. Let validation errors stop the request rather than sending it.
 */
final class WebRequestPolicy
{
    /**
     * Optionally accepts OData system segments and key predicates in API paths.
     */
    public function __construct(private bool $allowODataPathSyntax = false)
    {
    }

    /**
     * Builds a request for a path relative to the connection's base directory.
     */
    public function buildRequest(string $base, string $method, string $path, array $query, array $headers, array $overrides, ?string $body): RequestInterface
    {
        $uri = new Uri($base);
        if ($uri->getHost() === '' || ! in_array($uri->getScheme(), ['http', 'https'], true)
            || $uri->getUserInfo() !== '' || $uri->getFragment() !== '') {
            throw new InvalidArgumentException('The connection needs an explicit HTTP or HTTPS base URL without credentials or a fragment.');
        }
        $method = strtoupper($method);
        if (! preg_match('/\A[A-Z]+\z/', $method) || in_array($method, ['CONNECT', 'TRACE', 'TRACK'], true)) {
            throw new InvalidArgumentException('Invalid HTTP method.');
        }
        $this->checkPath($path);
        $basePath = trim($uri->getPath(), '/');
        $this->checkPath($basePath);
        $targetPath = '/' . ($basePath === '' ? '' : $basePath . '/') . $path;

        $pairs = [];
        foreach ($query as $name => $values) {
            foreach (is_array($values) ? $values : [$values] as $value) {
                if ($name === '' || ! is_scalar($value)) {
                    throw new InvalidArgumentException('Query values must be scalars or lists of scalars.');
                }
                $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
            }
        }
        $encodedQuery = implode('&', array_filter([$uri->getQuery(), implode('&', $pairs)], static fn(string $part): bool => $part !== ''));
        if (strlen($encodedQuery) > 8192 || strlen($body ?? '') > 65536) {
            throw new InvalidArgumentException('The request query or body is too large.');
        }
        $normalized = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string) $name);
            if (! in_array($name, ['accept', 'accept-language', 'content-type', 'if-match', 'if-none-match'], true)) {
                throw new InvalidArgumentException('This tool does not accept that request header.');
            }
            $normalized[$name] = $value;
        }
        foreach ($overrides as $name => $value) {
            $name = strtolower((string) $name);
            if (in_array($name, ['host', 'content-length', 'transfer-encoding', 'connection', 'upgrade', 'expect', 'te', 'trailer', 'proxy-connection'], true)) {
                throw new InvalidArgumentException('Routing and framing headers cannot be configured on the tool.');
            }
            $normalized[$name] = $value;
        }
        return new Request($method, $uri->withPath($targetPath)->withQuery($encodedQuery), $normalized, $body);
    }

    /**
     * Accepts simple path segments, including literal asterisks, without escapes or dot traversal.
     */
    public function checkPath(string $path): void
    {
        $segment = $this->allowODataPathSyntax ? "[a-zA-Z0-9._~\$(),'=*-]" : '[a-zA-Z0-9._~*-]';
        if (strlen($path) > 2048 || ! preg_match('#\A(?:' . $segment . '+/)*' . $segment . '*\z#', $path)
            || preg_match('#(?:\A|/)\.{1,2}(?:/|\z)#', $path)) {
            throw new InvalidArgumentException('Use a base-relative path without encoded characters, dot segments, or a query string.');
        }
    }

    /**
     * Ensures a list consists of exact strings or valid tilde-delimited regular expressions.
     *
     * @return string[]
     */
    public function validateRules(array $rules): array
    {
        foreach ($rules as $rule) {
            if (! is_string($rule) || (str_starts_with($rule, '~') && @preg_match($rule, '') === false)) {
                throw new InvalidArgumentException('HTTP rules must be strings or valid ~delimited~ regular expressions.');
            }
        }
        return array_values($rules);
    }

    /**
     * Matches one exact string or regular expression in a list.
     */
    public function matches(string $value, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (str_starts_with($rule, '~') ? preg_match($rule, $value) === 1 : $rule === $value) {
                return true;
            }
        }
        return false;
    }

    /**
     * Requires explicit approval for both the method and the caller-relative path.
     */
    public function checkEndpoint(string $method, string $path, array $methods, array $paths): void
    {
        if (! $this->matches($method, $methods) || ! $this->matches($path, $paths)) {
            throw new InvalidArgumentException('The HTTP method or path is not allowed.');
        }
    }

    /**
     * Checks the request after the connector has applied defaults, fixed parameters and authentication.
     */
    public function checkEffectiveRequest(RequestInterface $original, RequestInterface $effective, ?array $queries, ?array $params, ?array $bodies): void
    {
        $uri = $effective->getUri();
        $expected = $original->getUri();
        if ((string) $uri->withQuery('') !== (string) $expected->withQuery('')
            || $original->getMethod() !== $effective->getMethod()
            || $original->getHeader('Host') !== $effective->getHeader('Host')
            || $effective->getRequestTarget() !== ($uri->getPath() === '' ? '/' : $uri->getPath()) . ($uri->getQuery() === '' ? '' : '?' . $uri->getQuery())) {
            throw new InvalidArgumentException('The connector changed the approved HTTP destination or method.');
        }
        $this->checkQueryAndBody($effective, $queries, $params, $bodies);
    }

    /**
     * A redirect may change the endpoint, but not the origin or configured base path.
     */
    public function checkRedirect(RequestInterface $original, RequestInterface $redirect, string $path, array $methods, array $paths, ?array $queries, ?array $params, ?array $bodies): void
    {
        $origin = $original->getUri();
        $uri = $redirect->getUri();
        $basePath = substr($origin->getPath(), 0, strlen($origin->getPath()) - strlen($path));
        if ($uri->getScheme() !== $origin->getScheme() || $uri->getAuthority() !== $origin->getAuthority()
            || ! str_starts_with($uri->getPath(), $basePath)) {
            throw new InvalidArgumentException('The HTTP redirect leaves the approved connection base URL.');
        }
        $relativePath = substr($uri->getPath(), strlen($basePath));
        $this->checkPath($relativePath);
        $this->checkEndpoint($redirect->getMethod(), $relativePath, $methods, $paths);
        $this->checkQueryAndBody($redirect, $queries, $params, $bodies);
    }

    /**
     * Applies the same query string, parameter, and body rules to initial requests and redirects.
     */
    private function checkQueryAndBody(RequestInterface $request, ?array $queries, ?array $params, ?array $bodies): void
    {
        $query = $request->getUri()->getQuery();
        if (strlen($query) > 8192 || ($queries !== null && ! $this->matches($query, $queries))) {
            throw new InvalidArgumentException('The HTTP query string is not allowed.');
        }
        if ($params !== null && $query !== '') {
            foreach (explode('&', $query) as $pair) {
                [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $name = urldecode($name);
                if ($name === '' || str_contains($name, '=') || ! $this->matches($name . '=' . urldecode($value), $params)) {
                    throw new InvalidArgumentException('An HTTP query parameter is not allowed.');
                }
            }
        }
        $body = $request->getBody();
        if ($body->getSize() === null || $body->getSize() > 65536
            || ($bodies !== null && ! $this->matches((string) $body, $bodies))) {
            throw new InvalidArgumentException('The HTTP request body is not allowed.');
        }
    }
}
